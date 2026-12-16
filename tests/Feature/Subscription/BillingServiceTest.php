<?php

// src/tests/Feature/Subscription/BillingServiceTest.php
declare(strict_types=1);

namespace Tests\Feature\Subscription;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use App\Services\SubscriptionBillingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function activeSub(string $status = 'active', string $nextBilling = '2026-03-15'): Subscription
    {
        $user = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $user->id, 'name' => 'Acme', 'personal_team' => false]);
        $customer = Customer::factory()->create(['team_id' => $team->id]);
        $plan = Plan::create(['name' => 'Pro', 'amount' => 50, 'interval' => 'monthly', 'team_id' => $team->id]);

        return Subscription::create([
            'customer_id' => $customer->id, 'plan_id' => $plan->id, 'status' => $status,
            'started_at' => '2026-03-15', 'next_billing_date' => $nextBilling, 'team_id' => $team->id,
        ]);
    }

    public function test_catch_up_generates_a_draft_invoice_per_missed_cycle(): void
    {
        $sub = $this->activeSub(); // next_billing 2026-03-15, monthly, today 2026-06-15

        // Cycles due: 03-15, 04-15, 05-15, 06-15 (<= today) = 4.
        $count = app(SubscriptionBillingService::class)->generateDueInvoices($sub);

        $this->assertSame(4, $count);
        $invoices = Invoice::where('customer_id', $sub->customer_id)->get();
        $this->assertCount(4, $invoices);
        $first = $invoices->first();
        $this->assertSame('pending', $first->payment_status);
        $this->assertSame($sub->team_id, (int) $first->team_id);
        $this->assertSame('50.00', (string) $first->total_amount);
        $this->assertCount(1, $first->items);
        $this->assertSame('Pro', $first->items->first()->description);

        // Idempotent: re-run generates nothing new.
        $this->assertSame(0, app(SubscriptionBillingService::class)->generateDueInvoices($sub->fresh()));
    }

    public function test_paused_or_cancelled_subscription_bills_nothing(): void
    {
        $paused = $this->activeSub('paused');
        $cancelled = $this->activeSub('cancelled');

        $this->assertSame(0, app(SubscriptionBillingService::class)->generateDueInvoices($paused));
        $this->assertSame(0, app(SubscriptionBillingService::class)->generateDueInvoices($cancelled));
    }

    public function test_safety_cap_bounds_a_run(): void
    {
        $sub = $this->activeSub('active', '2020-01-15'); // far in the past, daily-ish overflow of cycles
        $sub->plan->update(['interval' => 'daily']);

        $count = app(SubscriptionBillingService::class)->generateDueInvoices($sub->fresh());

        $this->assertSame(120, $count); // capped
    }

    public function test_resume_after_pause_does_not_backbill_the_paused_window(): void
    {
        // Sub due monthly from 2026-03-15; today is 2026-06-15 (set in setUp).
        $sub = $this->activeSub('active', '2026-06-15'); // one cycle due now
        $service = app(SubscriptionBillingService::class);
        $this->assertSame(1, $service->generateDueInvoices($sub)); // bills 06-15, next -> 07-15

        $sub->pause();
        Carbon::setTestNow('2026-10-15'); // 3 cycles elapse while paused
        $this->assertSame(0, $service->generateDueInvoices($sub->fresh())); // paused: nothing

        $sub->fresh()->resume();
        // After resume, next_billing_date fast-forwarded to today (2026-10-15), NOT stuck at 07-15.
        $billed = $service->generateDueInvoices($sub->fresh());
        $this->assertSame(1, $billed); // only the current cycle, not the 3-month backlog
        $this->assertSame(2, Invoice::where('customer_id', $sub->customer_id)->count());
    }

    public function test_a_schedule_without_available_plan_evidence_does_not_bill_or_advance(): void
    {
        $subscription = $this->activeSub('active', '2026-06-15')->refresh();
        $before = $subscription->getRawOriginal();
        $events = Subscription::getEventDispatcher();
        Subscription::setEventDispatcher(clone $events);
        try {
            Subscription::retrieved(static function (Subscription $row): void {
                // Model an integration read whose related catalog plan is unavailable.
                $row->setRelation('plan', null);
            });
            $this->assertSame(0, app(SubscriptionBillingService::class)->generateDueInvoices($subscription));
        } finally {
            Subscription::setEventDispatcher($events);
        }

        $this->assertSame($before, $subscription->fresh()->getRawOriginal());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
    }

    public function test_stale_scheduler_snapshot_does_not_draft_the_same_cycle_twice(): void
    {
        $subscription = $this->activeSub('active', '2026-06-15');
        $stale = $subscription->fresh();
        $service = app(SubscriptionBillingService::class);

        $this->assertSame(1, $service->generateDueInvoices($subscription));
        $this->assertSame(0, $service->generateDueInvoices($stale));
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame('2026-07-15', $subscription->fresh()->next_billing_date->toDateString());
    }

    public function test_a_refused_schedule_advance_rolls_back_synthetic_invoice_and_line(): void
    {
        $subscription = $this->activeSub('active', '2026-06-15');
        $original = $subscription->fresh()->getRawOriginal();
        Subscription::updating(static fn (Subscription $row): ?bool => $row->isDirty('next_billing_date') ? false : null);
        try {
            app(SubscriptionBillingService::class)->generateDueInvoices($subscription);
            $this->fail('An uncommitted schedule advance must not leave a draft.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The draft billing cycle could not be saved.', $error->getMessage());
        }

        $this->assertSame($original, $subscription->fresh()->getRawOriginal());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
    }

    public function test_weekly_and_yearly_cycles_use_the_existing_plan_interval(): void
    {
        $weekly = $this->activeSub('active', '2026-06-15');
        $weekly->plan->update(['interval' => 'weekly']);
        $yearly = $this->activeSub('active', '2026-06-15');
        $yearly->plan->update(['interval' => 'yearly']);
        $service = app(SubscriptionBillingService::class);
        $this->assertSame(1, $service->generateDueInvoices($weekly));
        $this->assertSame(1, $service->generateDueInvoices($yearly));
        $this->assertSame('2026-06-22', $weekly->fresh()->next_billing_date->toDateString());
        $this->assertSame('2027-06-15', $yearly->fresh()->next_billing_date->toDateString());
        $this->assertDatabaseCount('invoices', 2);
    }

    public function test_unpersisted_invoice_does_not_leave_a_line_or_advance_the_subscription(): void
    {
        $subscription = $this->activeSub('active', '2026-06-15');
        Invoice::creating(static fn (): bool => false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The draft billing invoice could not be saved.');
        try {
            app(SubscriptionBillingService::class)->generateDueInvoices($subscription);
        } finally {
            $this->assertSame('2026-06-15', $subscription->fresh()->next_billing_date->toDateString());
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('invoice_items', 0);
        }
    }

    public function test_unpersisted_line_rolls_back_the_synthetic_header_and_schedule(): void
    {
        $subscription = $this->activeSub('active', '2026-06-15');
        InvoiceItem::creating(static fn (): bool => false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The draft billing line could not be saved.');
        try {
            app(SubscriptionBillingService::class)->generateDueInvoices($subscription);
        } finally {
            $this->assertSame('2026-06-15', $subscription->fresh()->next_billing_date->toDateString());
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('invoice_items', 0);
        }
    }
}

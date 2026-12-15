<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

it('generates a due invoice draft from the scheduled command and preserves history on a repeat run', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-12-08T00:00:00Z'));
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $template = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-12-01', 'is_recurring' => true, 'recurrence_frequency' => 'monthly',
        'recurrence_start' => '2026-12-01', 'recurrence_end' => '2026-12-31', 'total_amount' => '52.15']);

    $this->artisan('recurring:process')->expectsOutput('Generated 1 recurring document(s).')->assertExitCode(0);
    $occurrence = Invoice::query()->where('is_recurring', false)->sole();
    $before = $occurrence->getRawOriginal();
    expect($occurrence->team_id)->toBe($team->getKey())->and($occurrence->customer_id)->toBe($customer->getKey())
        ->and($occurrence->invoice_date->toDateString())->toBe('2026-12-01')
        ->and($occurrence->payment_status)->toBe('pending')->and($occurrence->journal_entry_id)->toBeNull();
    $this->artisan('recurring:process')->expectsOutput('Generated 0 recurring document(s).')->assertExitCode(0);
    expect($occurrence->fresh()->getRawOriginal())->toBe($before)
        ->and($template->fresh()->last_generated->toDateString())->toBe('2026-12-01')
        ->and(Invoice::count())->toBe(2)->and(JournalEntry::count())->toBe(0);
});

it('uses the persisted cursor when a recurring template was loaded by two workers', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-08T00:00:00Z'));
    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $customer = Customer::factory()->create(['team_id' => $team->id]);
    $template = Invoice::factory()->create(['team_id' => $team->id, 'customer_id' => $customer->id,
        'invoice_date' => '2026-12-01', 'total_amount' => '28.20', 'is_recurring' => true,
        'recurrence_frequency' => 'monthly', 'recurrence_start' => '2026-12-01', 'recurrence_end' => '2026-12-31']);
    $waitingWorker = $template->fresh();

    expect($waitingWorker->last_generated)->toBeNull()
        ->and($template->generateDue())->toBe(1)
        ->and($waitingWorker->generateDue())->toBe(0)
        ->and(Invoice::where('is_recurring', false)->sole()->journal_entry_id)->toBeNull()
        ->and($template->fresh()->last_generated->toDateString())->toBe('2026-12-01')
        ->and(JournalEntry::count())->toBe(0);
});

it('does not advance a template when the draft cannot be saved and continues the next template', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-12-08T00:00:00Z'));
    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $customer = Customer::factory()->create(['team_id' => $team->id]);
    $fields = ['team_id' => $team->id, 'customer_id' => $customer->id, 'invoice_date' => '2026-12-01',
        'is_recurring' => true, 'recurrence_frequency' => 'monthly', 'recurrence_start' => '2026-12-01'];
    $blocked = Invoice::factory()->create($fields + ['notes' => 'Synthetic blocked draft']);
    $healthy = Invoice::factory()->create($fields + ['notes' => 'Synthetic healthy draft']);

    $events = Invoice::getEventDispatcher();
    Invoice::setEventDispatcher(clone $events);
    try {
        Invoice::saving(fn (Invoice $invoice): ?bool => ! $invoice->exists && $invoice->notes === 'Synthetic blocked draft' ? false : null);
        $this->artisan('recurring:process')->expectsOutput('Generated 1 recurring document(s).')->assertSuccessful();
        expect($blocked->fresh()->last_generated)->toBeNull()
            ->and($healthy->fresh()->last_generated->toDateString())->toBe('2026-12-01')
            ->and(Invoice::where('is_recurring', false)->sole()->notes)->toBe('Synthetic healthy draft')
            ->and(JournalEntry::count())->toBe(0);
    } finally {
        Invoice::setEventDispatcher($events);
    }
    Http::assertNothingSent();
});

it('starts a fresh recurring invoice without copying external identities, journal links or reminder history', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-12-08T00:00:00Z'));
    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $customer = Customer::factory()->create(['team_id' => $team->id]);
    $journal = JournalEntry::factory()->create(['team_id' => $team->id]);
    $template = Invoice::factory()->create(['team_id' => $team->id, 'customer_id' => $customer->id,
        'invoice_date' => '2026-12-01', 'total_amount' => '28.20', 'is_recurring' => true,
        'recurrence_frequency' => 'monthly', 'recurrence_start' => '2026-12-01',
        'journal_entry_id' => $journal->id, 'qbo_id' => 'synthetic-source-qbo', 'qbo_sync_token' => '2',
        'last_reminder_sent_at' => '2026-12-07', 'reminders_sent' => 2]);

    expect($template->generateDue())->toBe(1);
    $child = Invoice::where('is_recurring', false)->sole();
    expect($child->journal_entry_id)->toBeNull()
        ->and($child->qbo_id)->toBeNull()->and($child->qbo_sync_token)->toBeNull()
        ->and((int) $child->reminders_sent)->toBe(0)->and($child->last_reminder_sent_at)->toBeNull()
        ->and((int) $template->fresh()->journal_entry_id)->toBe((int) $journal->id)
        ->and($template->fresh()->qbo_id)->toBe('synthetic-source-qbo')
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
});

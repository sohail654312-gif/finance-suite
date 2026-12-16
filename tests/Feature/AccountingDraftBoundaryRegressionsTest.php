<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalCandidateSnapshot;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

it('requires a workspace before creating accounting entries for an imported source whose team is unresolved', function (string $kind): void {
    Http::preventStrayRequests();
    $invoice = Invoice::factory()->create(['team_id' => null, 'total_amount' => '42.09'])->refresh();
    $payment = Payment::create([
        'team_id' => null, 'invoice_id' => $invoice->getKey(),
        'payment_date' => '2026-12-16', 'payment_amount' => '22.02',
    ])->refresh();
    $before = [$invoice->getRawOriginal(), $payment->getRawOriginal()];

    $operation = match ($kind) {
        'invoice' => fn () => app(InvoicePostingService::class)->post($invoice),
        'payment' => fn () => app(PaymentPostingService::class)->post($payment),
    };
    expect($operation)->toThrow(RuntimeException::class, ucfirst($kind).' must belong to a team.')
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and([$invoice->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal()])->toBe($before);
    Http::assertNothingSent();
})->with(['invoice', 'payment']);

it('keeps native invoice approval pending until the document being reviewed has actually been saved', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $invoice = Invoice::factory()->create([
        'team_id' => $team->getKey(), 'total_amount' => '42.09', 'approval_status' => 'pending',
    ])->refresh();
    $before = $invoice->getRawOriginal();
    expect($invoice->approvalAmount())->toBe(42.09)->and($invoice->isPending())->toBeTrue();
    $invoice->total_amount = '51.42';
    expect(fn () => $invoice->markApproved())->toThrow(ApprovalDeniedException::class, 'Save the document before approving it.')
        ->and($invoice->fresh()->getRawOriginal())->toBe($before)
        ->and($invoice->fresh()->isPending())->toBeTrue()
        ->and(ApprovalRequest::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not silently coerce invalid source amounts in independent review snapshots', function (mixed $amount): void {
    expect(fn () => ApprovalCandidateSnapshot::decimal($amount))
        ->toThrow(ApprovalDeniedException::class, 'Approval amounts must be exact non-negative decimals.');
    expect(ApprovalCandidateSnapshot::decimal('20.01'))->toBe('20.01');
})->with([[-1], ['12.005'], [null]]);

it('updates the supplier bill subtotal from a locally imported line only once with the model-level import method', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $vendor = Vendor::factory()->create(['team_id' => $team->getKey()]);
    $bill = Bill::factory()->create([
        'team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(), 'status' => 'draft', 'total_amount' => '0.00',
    ]);
    $line = $bill->items()->make(['description' => 'Synthetic import line', 'quantity' => 2, 'unit_price' => '6.03']);

    expect($line->saveOrIgnore())->toBeTrue()
        ->and($bill->fresh()->total_amount)->toBe('12.06')
        ->and($bill->items()->count())->toBe(1)
        ->and(fn () => $line->saveOrIgnore())->toThrow(LogicException::class, 'Cannot use saveOrIgnore on an existing model.')
        ->and($bill->fresh()->total_amount)->toBe('12.06')
        ->and($bill->items()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('can abandon unsaved draft records without changing an existing customer, supplier or review policy', function (): void {
    $customer = Customer::factory()->create();
    $vendor = Vendor::factory()->create();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $rule = ApprovalRule::create([
        'team_id' => $team->getKey(), 'approvable_type' => 'Invoice', 'min_amount' => '1.00',
        'steps' => ['manager'], 'is_active' => true,
    ]);
    $before = [$customer->fresh()->getRawOriginal(), $vendor->fresh()->getRawOriginal(), $rule->fresh()->getRawOriginal()];

    foreach ([new Customer(), new Vendor(), new Payment(), new ApprovalRule()] as $draft) {
        expect($draft->delete())->toBeNull();
    }

    expect([$customer->fresh()->getRawOriginal(), $vendor->fresh()->getRawOriginal(), $rule->fresh()->getRawOriginal()])->toBe($before)
        ->and(Payment::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('records an ordinary sales confirmation without drafting an invoice until a separate conversion', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $order = SalesOrder::create([
        'team_id' => $team->getKey(), 'customer_id' => $customer->getKey(), 'order_date' => '2026-12-16',
        'status' => 'draft', 'subtotal_amount' => '8.25', 'tax_amount' => '0.00', 'total_amount' => '8.25',
    ]);

    $order->confirm();

    expect($order->fresh()->status)->toBe('confirmed')
        ->and($order->fresh()->total_amount)->toBe('8.25')
        ->and($order->invoice()->exists())->toBeFalse()
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('leaves a supplier bill open when a stale operator attribution no longer matches the signed-in recorder', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $priorRecorder = User::factory()->create();
    $team->users()->attach($priorRecorder, ['role' => 'accountant']);
    $this->actingAs($owner->fresh());
    $vendor = Vendor::factory()->create(['team_id' => $team->getKey()]);
    $bill = Bill::factory()->create([
        'team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(), 'status' => 'open',
        'total_amount' => '80.11', 'amount_paid' => '0.00',
    ])->refresh();
    $before = $bill->getRawOriginal();

    $payment = new BillPayment();
    $payment->forceFill([
        'bill_id' => $bill->getKey(), 'requested_by' => $priorRecorder->getKey(),
        'amount' => '15.00', 'payment_date' => '2026-12-16',
    ]);

    expect(fn () => $payment->save())->toThrow(DomainException::class, 'Payment maker must be the authenticated recorder.')
        ->and($bill->fresh()->getRawOriginal())->toBe($before)
        ->and($bill->payments()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRequest;
use App\Models\Bill;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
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

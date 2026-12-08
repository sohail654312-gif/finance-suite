<?php

declare(strict_types=1);

use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\Payments\Pages\CreatePayment;
use App\Filament\App\Resources\Payments\Pages\EditPayment;
use App\Filament\App\Resources\Payments\Pages\ListPayments;
use App\Filament\App\Resources\Payments\PaymentResource;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(new DateTimeImmutable('2026-11-05T09:00:00Z'));
    $this->preparer = User::factory()->create();
    $this->receiptTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->preparer);
    $this->receiptTeam->forceFill(['accounting_setup_completed_at' => now(), 'accounting_setup' => ['currency' => 'PKR']])->save();
    $this->preparer = $this->preparer->fresh();
    $this->reviewer = User::factory()->create(['current_team_id' => $this->receiptTeam->getKey()]);
    $this->receiptTeam->users()->attach($this->reviewer, ['role' => 'accountant']);
    setPermissionsTeamId($this->receiptTeam->getKey());
    Role::findOrCreate('manager', 'web');
    $this->reviewer->assignRole('manager');
    $this->preparer->assignRole('manager');
    $this->actingAs($this->preparer);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);

    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->receiptTeam);
    $pkr = Currency::query()->firstOrCreate(['code' => 'PKR'], ['name' => 'Pakistani rupee', 'symbol' => 'Rs']);
    $accounts = Account::query()->where('team_id', $this->receiptTeam->getKey());
    (clone $accounts)->update(['currency_id' => $pkr->getKey()]);
    $this->cash = (clone $accounts)->where('account_number', 1000)->sole();
    $this->receivable = (clone $accounts)->where('account_number', 1100)->sole();

    $customer = Customer::factory()->create(['team_id' => $this->receiptTeam->getKey()]);
    $this->invoice = Invoice::factory()->create([
        'team_id' => $this->receiptTeam->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-11-05', 'due_date' => '2026-11-15', 'total_amount' => '123.89', 'payment_status' => 'pending',
    ]);
    app(InvoicePostingService::class)->post($this->invoice);
    ApprovalRule::create(['team_id' => $this->receiptTeam->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);

    $this->travelTo(new DateTimeImmutable('2026-11-18T10:15:00Z'));
    $this->receiptForm = ['invoice_id' => $this->invoice->getKey(), 'payment_date' => '2026-11-18', 'payment_amount' => '31.27'];
    Livewire::test(CreatePayment::class)->fillForm($this->receiptForm)->call('create')->assertHasNoFormErrors();
    $this->receipt = $this->invoice->payments()->sole();
    expect($this->receipt->created_at->equalTo(now()))->toBeTrue();
});

function receiptReviewBook(Invoice $invoice, Account $cash, Account $receivable): array
{
    return [
        $invoice->fresh()->getRawOriginal(), $invoice->payments()->orderBy('payment_id')->get()->map->getRawOriginal()->all(),
        JournalEntry::query()->with('lines')->orderBy('id')->get()->toArray(),
        ApprovalRequest::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
        ApprovalStep::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
        AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all(), $cash->fresh()->balance, $receivable->fresh()->balance,
    ];
}

it('requires fresh independent staff review of a materially edited receipt before posting exactly once', function (): void {
    $sourceKey = 'Payment:'.$this->receipt->getKey();
    $book = fn (): array => receiptReviewBook($this->invoice, $this->cash, $this->receivable);
    $invoiceJournal = $this->invoice->fresh()->journalEntry->load('lines')->toArray();
    $drafts = fn () => JournalEntry::query()->where('generated_source', $sourceKey);
    $edit = fn () => Livewire::test(EditPayment::class, ['record' => $this->receipt->getKey()]);
    $list = fn () => Livewire::test(ListPayments::class);
    $control = fn (string $date) => $this->getJson('/api/v1/general-ledger/controls?as_of='.$date);
    $this->travelTo(new DateTimeImmutable('2026-11-18T10:30:00Z'));
    $list()->callTableAction('submitGeneratedJournal', $this->receipt)->assertHasNoActionErrors();
    $first = $drafts()->sole();
    $firstRequest = $first->approvalRequest()->sole();
    $firstStep = $firstRequest->steps()->sole();
    expect($first->generated_prepared_by)->toBe($this->preparer->getKey())
        ->and($firstRequest->requested_by)->toBe($this->preparer->getKey())
        ->and($firstRequest->created_at->equalTo(now()))->toBeTrue()
        ->and($firstRequest->approved_amount)->toBe('31.27');
    expect($firstRequest->status)->toBe('pending')->and($first->is_posted)->toBeFalse();
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$firstStep]);

    $this->actingAs($this->reviewer);
    $this->travelTo(new DateTimeImmutable('2026-11-18T11:00:00Z'));
    $review = Livewire::test(PendingApprovals::class)->mountTableAction('approve', $firstStep);
    expect($review->instance()->getMountedAction()?->getModalDescription())
        ->toContain($sourceKey, '2026-11-18', 'debit 31.27, credit 0.00', 'debit 0.00, credit 31.27');
    $review->callMountedAction()->assertNotified('Step approved');
    expect($firstRequest->fresh()->status)->toBe('approved')
        ->and($firstStep->fresh()->decided_by)->toBe($this->reviewer->getKey())
        ->and($firstStep->fresh()->decided_at->equalTo(now()))->toBeTrue();
    $oldEvidence = fn (): array => [$first->fresh()->load('lines')->toArray(), $firstRequest->fresh()->getRawOriginal(), $firstStep->fresh()->getRawOriginal()];
    $prior = $oldEvidence();

    $this->actingAs($this->preparer);
    $beforeInvalid = $book();
    $edit()->fillForm(['payment_amount' => 'not an amount'])->call('save')->assertHasFormErrors(['payment_amount' => 'numeric']);
    expect($book())->toBe($beforeInvalid);
    $this->travelTo(new DateTimeImmutable('2026-11-18T12:00:00Z'));
    $edit()->assertFormSet($this->receiptForm)->fillForm(['payment_amount' => '42.36'])->call('save')->assertHasNoFormErrors();
    $receipt = $this->receipt->fresh();
    expect($receipt->getKey())->toBe($this->receipt->getKey())
        ->and($receipt->invoice_id)->toBe($this->invoice->getKey())
        ->and($receipt->payment_amount)->toBe('42.36')
        ->and($receipt->updated_at->equalTo(now()))->toBeTrue()
        ->and($receipt->journal_entry_id)->toBeNull()->and($oldEvidence())->toBe($prior);

    $beforeDenial = $book();
    $list()->callTableAction('postToLedger', $receipt)->assertNotified(PanelNotification::make()
        ->title('Cannot post payment')->body('Submit the current generated journal for review before posting.')->danger());
    expect($book())->toBe($beforeDenial)->and($drafts()->count())->toBe(1);
    Sanctum::actingAs($this->preparer, ['general-ledger:read']);
    $control('2026-11-18')->assertOk()->assertJsonPath('receivables.posted_source_balance', '123.89')
        ->assertJsonPath('receivables.ledger_balance', '123.89')->assertJsonPath('cash_ledger_balance', '0.00')
        ->assertJsonPath('receivables.variance', '0.00')->assertJsonPath('pending_postings.receipts', 1);

    $this->travelTo(new DateTimeImmutable('2026-11-18T12:45:00Z'));
    $list()->callTableAction('submitGeneratedJournal', $receipt)->assertHasNoActionErrors();
    $second = $drafts()->whereKeyNot($first->getKey())->sole();
    $secondRequest = $second->approvalRequest()->sole();
    $secondStep = $secondRequest->steps()->sole();
    expect($second->reference_number)->toBe((string) $receipt->getKey())
        ->and($second->generated_fingerprint)->not->toBe($first->generated_fingerprint)
        ->and($secondRequest->requested_by)->toBe($this->preparer->getKey())
        ->and($secondRequest->created_at->equalTo(now()))->toBeTrue()
        ->and($secondRequest->approved_amount)->toBe('42.36')->and($secondRequest->status)->toBe('pending');
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$secondStep]);

    $this->actingAs($this->reviewer);
    $this->travelTo(new DateTimeImmutable('2026-11-18T13:10:00Z'));
    $review = Livewire::test(PendingApprovals::class)->mountTableAction('approve', $secondStep);
    expect($review->instance()->getMountedAction()?->getModalDescription())
        ->toContain($sourceKey, '2026-11-18', 'debit 42.36, credit 0.00', 'debit 0.00, credit 42.36');
    $review->callMountedAction()->assertNotified('Step approved');
    expect($secondRequest->fresh()->status)->toBe('approved')->and($secondStep->fresh()->decided_by)->toBe($this->reviewer->getKey())
        ->and($secondStep->fresh()->decided_at->equalTo(now()))->toBeTrue()
        ->and($second->fresh()->is_posted)->toBeFalse()->and($receipt->fresh()->journal_entry_id)->toBeNull()
        ->and($this->cash->fresh()->balance)->toBe('0.00')->and($this->receivable->fresh()->balance)->toBe('123.89');

    $this->actingAs($this->preparer);
    $this->travelTo(new DateTimeImmutable('2026-11-19T08:45:00Z'));
    $list()->callTableAction('postToLedger', $receipt)->assertNotified('Posted to ledger (entry '.$second->getKey().').');
    $posted = $second->fresh();
    $remaining = bcsub('123.89', '42.36', 2);
    expect($posted->isBalanced())->toBeTrue()->and($posted->entry_date->toDateString())->toBe('2026-11-18')
        ->and($posted->posted_at->equalTo(now()))->toBeTrue()->and($posted->lines()->count())->toBe(2)
        ->and($posted->lines()->where('account_id', $this->cash->getKey())->sole()->debit_amount)->toBe('42.36')
        ->and($posted->lines()->where('account_id', $this->receivable->getKey())->sole()->credit_amount)->toBe('42.36')
        ->and($receipt->fresh()->journal_entry_id)->toBe($posted->getKey())
        ->and($drafts()->where('is_posted', true)->count())->toBe(1)->and($oldEvidence())->toBe($prior)
        ->and($this->invoice->fresh()->journalEntry->load('lines')->toArray())->toBe($invoiceJournal)
        ->and($this->invoice->fresh()->payment_status)->toBe('partial')->and($this->invoice->payments()->count())->toBe(1)
        ->and($this->cash->fresh()->balance)->toBe('42.36')->and($this->receivable->fresh()->balance)->toBe($remaining);

    $after = $book();
    $list()->assertTableActionHidden('postToLedger', $receipt->fresh())->assertTableActionHidden('edit', $receipt->fresh());
    $this->get(PaymentResource::getUrl('edit', ['record' => $receipt], panel: 'app'))->assertForbidden();
    expect(app(PaymentPostingService::class)->post($receipt)->getKey())->toBe($posted->getKey());
    Sanctum::actingAs($this->preparer, ['general-ledger:read']);
    $control('2026-11-17')->assertOk()->assertJsonPath('receivables.ledger_balance', '123.89')
        ->assertJsonPath('cash_ledger_balance', '0.00');
    $control('2026-11-18')->assertOk()->assertJsonPath('receivables.posted_source_balance', $remaining)
        ->assertJsonPath('receivables.ledger_balance', $remaining)->assertJsonPath('cash_ledger_balance', '42.36')
        ->assertJsonPath('receivables.variance', '0.00')->assertJsonPath('pending_postings.receipts', 0);
    $this->getJson('/api/v1/general-ledger/cash-flow?start_date=2026-11-18&end_date=2026-11-18')->assertOk()
        ->assertJsonPath('currency', 'PKR')->assertJsonPath('beginning_cash', '0.00')
        ->assertJsonPath('operating_activities.cash_receipts', '42.36')->assertJsonPath('ending_cash', '42.36')
        ->assertJsonPath('reconciliation_variance', '0.00');
    expect($book())->toBe($after);
});

it('excludes rejected and pending receipt drafts from posted-only AR and dated cash reports', function (): void {
    $list = fn () => Livewire::test(ListPayments::class);
    $drafts = fn () => JournalEntry::query()->where('generated_source', 'Payment:'.$this->receipt->getKey());
    $book = fn (): array => receiptReviewBook($this->invoice, $this->cash, $this->receivable);
    $edit = fn () => Livewire::test(EditPayment::class, ['record' => $this->receipt->getKey()]);
    $this->travelTo(new DateTimeImmutable('2026-11-19T08:00:00Z'));
    $edit()->fillForm(['payment_amount' => '0.00'])->call('save')->assertHasNoFormErrors();
    $beforeInvalid = $book();
    $list()->callTableAction('submitGeneratedJournal', $this->receipt->fresh())->assertNotified(PanelNotification::make()
        ->title('Cannot submit generated journal')->body('Payment amount must be positive.')->danger());
    expect($book())->toBe($beforeInvalid)->and($drafts()->doesntExist())->toBeTrue();
    $edit()->fillForm(['payment_amount' => '31.27'])->call('save')->assertHasNoFormErrors();
    $list()->callTableAction('submitGeneratedJournal', $this->receipt)->assertHasNoActionErrors();
    $rejected = $drafts()->sole();
    $request = $rejected->approvalRequest()->sole();
    $step = $request->steps()->sole();
    $this->actingAs($this->reviewer);
    $reason = 'Synthetic remittance differs from the recorded amount';
    $this->travelTo(new DateTimeImmutable('2026-11-19T09:15:00Z'));
    Livewire::test(PendingApprovals::class)->callTableAction('reject', $step, data: ['reason' => $reason])->assertNotified('Step rejected');
    expect($request->fresh()->status)->toBe('rejected')
        ->and($step->fresh()->reason)->toBe($reason)->and($step->fresh()->decided_by)->toBe($this->reviewer->getKey())
        ->and($step->fresh()->decided_at->equalTo(now()))->toBeTrue();
    $this->actingAs($this->preparer);
    $beforeDenial = $book();
    $list()->callTableAction('postToLedger', $this->receipt)->assertNotified('Cannot post payment');
    expect($book())->toBe($beforeDenial);

    $edit()->fillForm(['payment_amount' => '16.24'])->call('save')->assertHasNoFormErrors();
    $list()->callTableAction('submitGeneratedJournal', $this->receipt->fresh())->assertHasNoActionErrors();
    $pending = $drafts()->whereKeyNot($rejected->getKey())->sole();
    expect($pending->approvalRequest()->sole()->status)->toBe('pending')->and($pending->is_posted)->toBeFalse()
        ->and($request->fresh()->status)->toBe('rejected')->and($step->fresh()->reason)->toBe($reason)
        ->and($this->receipt->fresh()->journal_entry_id)->toBeNull();

    $postedAr = $this->invoice->journalEntry->lines()->where('account_id', $this->receivable->getKey())->sole()->debit_amount;
    expect($postedAr)->toBe('123.89')->and(JournalEntry::query()->where('is_posted', true)->count())->toBe(1);
    $beforeReports = $book();
    Sanctum::actingAs($this->preparer, ['general-ledger:read']);
    $endpoint = '/api/v1/general-ledger/';
    $this->getJson($endpoint.'controls?as_of=2026-11-18')->assertOk()->assertJsonPath('receivables.ledger_balance', $postedAr)
        ->assertJsonPath('receivables.posted_source_balance', $postedAr)->assertJsonPath('receivables.variance', '0.00')
        ->assertJsonPath('cash_ledger_balance', '0.00')->assertJsonPath('pending_postings.receipts', 1);
    foreach (['2026-11-17', '2026-11-18', '2026-11-19'] as $endDate) {
        $this->getJson($endpoint.'cash-flow?start_date=2026-11-17&end_date='.$endDate)->assertOk()
            ->assertJsonPath('currency', 'PKR')->assertJsonPath('period.end_date', $endDate)
            ->assertJsonPath('operating_activities.cash_receipts', '0.00')->assertJsonPath('beginning_cash', '0.00')
            ->assertJsonPath('ending_cash', '0.00')->assertJsonPath('reconciliation_variance', '0.00');
    }
    $this->getJson($endpoint.'cash-flow?start_date=2026-11-19&end_date=2026-11-18')
        ->assertUnprocessable()->assertJsonValidationErrors('end_date');
    expect($book())->toBe($beforeReports);
});

it('removes only eligible drafts in ordinary single and mixed Payments deletion', function (): void {
    ApprovalRule::query()->where('team_id', $this->receiptTeam->getKey())->update(['min_amount' => '10.00']);
    $record = function (string $amount): Payment {
        Livewire::test(CreatePayment::class)->fillForm([...$this->receiptForm, 'payment_amount' => $amount])
            ->call('create')->assertHasNoFormErrors();

        return $this->invoice->payments()->latest('payment_id')->firstOrFail();
    };
    $payments = fn () => Livewire::test(ListPayments::class);
    $submit = function (Payment $receipt) use ($payments): JournalEntry {
        $payments()->callTableAction('submitGeneratedJournal', $receipt)->assertHasNoActionErrors();

        return JournalEntry::query()->where('generated_source', 'Payment:'.$receipt->getKey())->sole();
    };
    $history = $submit($this->receipt);
    $pendingLegacy = $record('9.13');
    $payments()->callTableAction('postToLedger', $pendingLegacy)->assertHasNoActionErrors();
    $legacy = $pendingLegacy->fresh();
    expect($legacy->journalEntry->is_posted)->toBeTrue()->and($legacy->journalEntry->generated_source)->toBeNull();

    $posted = $record('20.58');
    $postedDraft = $submit($posted);
    $request = $postedDraft->approvalRequest()->sole();
    $step = $request->steps()->sole();
    $this->actingAs($this->reviewer);
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $step)->assertNotified('Step approved');
    $this->actingAs($this->preparer);
    $payments()->callTableAction('postToLedger', $posted)->assertNotified('Posted to ledger (entry '.$postedDraft->getKey().').');
    $posted = $posted->fresh();
    $single = $record('6.12');
    $bulk = $record('8.14');

    $book = fn (): array => receiptReviewBook($this->invoice, $this->cash, $this->receivable);
    $before = $book();
    $expected = function (Payment ...$removed) use ($before): array {
        $keys = array_map(fn (Payment $receipt) => $receipt->getKey(), $removed);
        $snapshot = $before;
        $snapshot[1] = array_values(array_filter($snapshot[1], fn (array $row): bool => ! in_array($row['payment_id'], $keys, true)));

        return $snapshot;
    };

    Livewire::test(EditPayment::class, ['record' => $this->receipt->getKey()])->assertActionHidden('delete');
    $this->get(PaymentResource::getUrl('edit', ['record' => $posted], panel: 'app'))->assertForbidden();
    expect($pendingLegacy->delete())->toBeFalse()->and($book())->toBe($before);

    Livewire::test(EditPayment::class, ['record' => $single->getKey()])->callAction('delete')->assertHasNoActionErrors();
    expect($single->fresh())->toBeNull()->and($book())->toBe($expected($single));

    $payments()->assertCanSeeTableRecords([$posted, $legacy, $this->receipt, $bulk])
        ->callTableBulkAction('delete', [$posted, $legacy, $this->receipt, $bulk])->assertHasNoTableBulkActionErrors();
    expect($bulk->fresh())->toBeNull()->and($book())->toBe($expected($single, $bulk));

    $payments()->callTableBulkAction('delete', [$posted, $legacy])->assertHasNoTableBulkActionErrors();
    expect($book())->toBe($expected($single, $bulk))
        ->and($posted->fresh()->journal_entry_id)->toBe($postedDraft->getKey())
        ->and($request->fresh()->status)->toBe('approved')->and($step->fresh()->decided_by)->toBe($this->reviewer->getKey())
        ->and($history->approvalRequest()->sole()->status)->toBe('pending');

    Sanctum::actingAs($this->preparer, ['general-ledger:read']);
    $this->getJson('/api/v1/general-ledger/controls?as_of=2026-11-18')->assertOk()
        ->assertJsonPath('receivables.ledger_balance', '94.18')->assertJsonPath('receivables.posted_source_balance', '94.18')
        ->assertJsonPath('cash_ledger_balance', '29.71')->assertJsonPath('receivables.variance', '0.00');
    expect($book())->toBe($expected($single, $bulk));
});

it('keeps review-required receipts unposted through the operator command and skips a posted retry', function (): void {
    $receipt = $this->receipt;
    $book = fn (): array => receiptReviewBook($this->invoice, $this->cash, $this->receivable);
    $args = ['payment' => $receipt->getKey()];
    $before = $book();
    $this->artisan('payments:post', $args)->expectsOutput('Submit the current generated journal for review before posting.')->assertFailed();
    expect($book())->toBe($before);

    Livewire::test(ListPayments::class)->callTableAction('submitGeneratedJournal', $receipt)->assertHasNoActionErrors();
    $journal = JournalEntry::query()->where('generated_source', 'Payment:'.$receipt->getKey())->sole();
    $request = $journal->approvalRequest()->sole();
    $step = $request->steps()->sole();
    $pending = $book();
    $this->artisan('payments:post', $args)->expectsOutput('The current document requires approval of its submitted financial facts.')->assertFailed();
    expect($book())->toBe($pending)->and($receipt->fresh()->journal_entry_id)->toBeNull();

    $this->actingAs($this->reviewer);
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $step)->assertNotified('Step approved');
    $decision = [$request->fresh()->getRawOriginal(), $step->fresh()->getRawOriginal()];
    $this->actingAs($this->preparer);
    $this->artisan('payments:post', $args)->assertSuccessful();
    $posted = $receipt->fresh()->journalEntry;
    expect($posted->getKey())->toBe($journal->getKey())->and($posted->isBalanced())->toBeTrue()
        ->and($this->cash->fresh()->balance)->toBe('31.27')->and($this->receivable->fresh()->balance)->toBe('92.62')
        ->and([$request->fresh()->getRawOriginal(), $step->fresh()->getRawOriginal()])->toBe($decision);
    $after = $book();
    $this->artisan('payments:post', $args)->expectsOutput("Payment {$receipt->getKey()} already posted (entry {$posted->getKey()}); skipped.")->assertSuccessful();
    expect($book())->toBe($after)->and(JournalEntry::query()->where('is_posted', true)->count())->toBe(2);
});

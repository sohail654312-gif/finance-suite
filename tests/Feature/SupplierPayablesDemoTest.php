<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\Bills\Pages\CreateBill;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Filament\App\Resources\Bills\RelationManagers\PaymentsRelationManager;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Services\ApprovalService;
use App\Services\BillPaymentPostingService;
use App\Services\GeneralLedgerService;
use App\Services\NativeControlReconciliationService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SupplierPayablesDemo;

it('runs the synthetic PKR supplier-payables demo through Bills and Pending Approvals', function (): void {
    Http::preventStrayRequests();
    $demo = SupplierPayablesDemo::seed();
    $this->actingAs($demo->preparer);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);

    $readState = fn (): array => collect([
        'bills' => 'bill_id', 'bill_payments' => 'payment_id', 'vendor_credit_applications' => 'application_id',
        'journal_entries' => 'id', 'journal_entry_lines' => 'id', 'accounts' => 'id',
        'approval_requests' => 'id', 'approval_steps' => 'id', 'audit_logs' => 'id',
    ])->map(fn (string $key, string $table): array => DB::table($table)->orderBy($key)->get()->map(fn (object $record): array => (array) $record)->all())->all();

    $checkControl = function (string $balance, string $cash, int $pending): void {
        $snapshot = app(NativeControlReconciliationService::class)->snapshot(SupplierPayablesDemo::PAYMENT_DATE);
        expect($snapshot['payables'])->toBe(['ledger_balance' => $balance, 'posted_source_balance' => $balance,
            'variance' => '0.00', 'unsupported_credit_applications' => 0])
            ->and($snapshot['balances_agree'])->toBeTrue()
            ->and($snapshot['cash_ledger_balance'])->toBe($cash)
            ->and($snapshot['pending_postings']['bill_payments'])->toBe($pending);
    };

    Livewire::test(CreateBill::class)->fillForm([
        'vendor_id' => $demo->supplier->getKey(), 'bill_date' => SupplierPayablesDemo::BILL_DATE, 'due_date' => '2027-01-01',
        'status' => 'draft', 'items' => [['account_id' => $demo->expense->getKey(), 'description' => 'Synthetic office services',
            'quantity' => 1, 'unit_price' => '100000.00']],
    ])->call('create')->assertHasNoFormErrors();

    $bill = Bill::sole();
    expect($bill->team_id)->toBe($demo->workspace->getKey())->and($bill->amount_due)->toBe('100000.00');
    Livewire::test(ListBills::class)->callTableAction('submitForApproval', $bill)->assertHasNoActionErrors();
    Livewire::test(ListBills::class)->callTableAction('postToLedger', $bill)->assertNotified('Bill posted to ledger');
    $billJournal = $bill->refresh()->journalEntry;
    expect($billJournal->is_posted)->toBeTrue()->and($billJournal->reference_number)->toBe('bill:'.$bill->getKey());
    $checkControl('100000.00', '100000.00', 0);

    $paymentData = ['payment_date' => SupplierPayablesDemo::PAYMENT_DATE, 'amount' => '30000.00', 'payment_method' => 'cash',
        'reference_number' => SupplierPayablesDemo::REFERENCE];
    Livewire::test(ListBills::class)->callTableAction('recordPaymentForReview', $bill, data: $paymentData)
        ->assertNotified('Supplier payment recorded for review');

    $payment = BillPayment::sole();
    $request = $payment->approvalRequest()->sole();
    $step = $request->steps()->sole();
    expect($payment->requested_by)->toBe($demo->preparer->getKey())->and($payment->approval_status)->toBe('pending')
        ->and($payment->journal_entry_id)->toBeNull()->and($request->requested_by)->toBe($demo->preparer->getKey())
        ->and($request->approved_amount)->toBe('30000.00')
        ->and($request->candidate_snapshot['bill_source']['journal_entry_id'])->toBe((string) $billJournal->getKey())
        ->and($request->candidate_snapshot['fields']['reference_number'])->toBe(SupplierPayablesDemo::REFERENCE)
        ->and($bill->refresh()->amount_due)->toBe('70000.00');
    $checkControl('100000.00', '100000.00', 1);

    $paymentsTable = fn () => Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $bill->fresh(), 'pageClass' => EditBill::class]);
    $beforeApproval = $readState();
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$step]);
    expect(fn () => app(ApprovalService::class)->approve($step, $demo->preparer))->toThrow(ApprovalDeniedException::class);
    $paymentsTable()->callTableAction('postToLedger', $payment)->assertNotified('Cannot post payment');
    expect($readState())->toBe($beforeApproval);

    $this->actingAs($demo->outsider);
    Livewire::test(ListBills::class)->assertCanNotSeeTableRecords([$bill]);
    Livewire::test(EditBill::class, ['record' => $bill->getRouteKey()])->assertNotFound();
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$step]);
    $paymentsTable()->assertForbidden();
    expect(fn () => app(BillPaymentPostingService::class)->recordForReview($bill, $paymentData))->toThrow(HttpException::class)
        ->and(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(HttpException::class)
        ->and($readState())->toBe($beforeApproval);

    $this->actingAs($demo->reviewer);
    Livewire::test(PendingApprovals::class)->assertCanSeeTableRecords([$step])->callTableAction('approve', $step)->assertNotified('Step approved');
    expect($payment->refresh()->approval_status)->toBe('approved')->and($payment->approved_by)->toBe($demo->reviewer->getKey())
        ->and($payment->journal_entry_id)->toBeNull()->and($step->fresh()->decided_by)->toBe($demo->reviewer->getKey())
        ->and($step->fresh()->status)->toBe('approved');
    $checkControl('100000.00', '100000.00', 1);

    $this->actingAs($demo->preparer);
    $paymentsTable()->assertCanSeeTableRecords([$payment])->callTableAction('postToLedger', $payment)->assertNotified('Supplier payment posted');
    $journal = $payment->refresh()->journalEntry;
    expect($payment->requested_by)->toBe($demo->preparer->getKey())->and($payment->approved_by)->toBe($demo->reviewer->getKey())
        ->and($bill->refresh()->amount_paid)->toBe('30000.00')->and($bill->amount_due)->toBe('70000.00')
        ->and($journal->team_id)->toBe($demo->workspace->getKey())->and($journal->is_posted)->toBeTrue()
        ->and($journal->reference_number)->toBe('bill-payment:'.$payment->getKey())
        ->and(JournalEntry::query()->where('reference_number', $journal->reference_number)->count())->toBe(1);
    $journalLines = fn (JournalEntry $entry): array => $entry->lines()->with('account')->get()->mapWithKeys(
        fn ($line): array => [$line->account->account_number => [$line->debit_amount, $line->credit_amount]]
    )->sortKeys()->all();
    expect($billJournal->lines()->count())->toBe(2)->and($journalLines($billJournal))->toBe([
        2000 => ['0.00', '100000.00'], 5100 => ['100000.00', '0.00'],
    ])->and($journal->lines()->count())->toBe(2)->and($journalLines($journal))->toBe([
        1000 => ['0.00', '30000.00'], 2000 => ['30000.00', '0.00'],
    ]);
    $checkControl('70000.00', '70000.00', 0);

    $posted = $readState();
    $paymentsTable()->assertTableActionHidden('postToLedger', $payment);
    expect(app(BillPaymentPostingService::class)->post($payment)->getKey())->toBe($journal->getKey());
    Livewire::test(ListJournalEntries::class)->assertCanSeeTableRecords([$journal])->callTableAction('reverse', $journal)->assertNotified('Error reversing journal entry');
    expect(fn () => $journal->reverse())->toThrow(DomainException::class, 'controlled accounts payable correction');
    expect($readState())->toBe($posted);

    $trial = app(GeneralLedgerService::class)->getTrialBalance(SupplierPayablesDemo::PAYMENT_DATE)->keyBy('account_id');
    $ap = Account::query()->where('team_id', $demo->workspace->getKey())->where('account_number', 2000)->sole();
    expect($trial[$ap->getKey()])->toMatchArray(['currency' => 'PKR', 'debit' => '0.00', 'credit' => '70000.00']);
    foreach (['debit', 'credit'] as $column) {
        expect($trial->reduce(fn (string $total, array $row): string => bcadd($total, $row[$column], 2), '0.00'))->toBe('170000.00');
    }

    Sanctum::actingAs($demo->preparer, ['general-ledger:read']);
    $this->getJson('/api/v1/general-ledger/controls?as_of='.SupplierPayablesDemo::PAYMENT_DATE)->assertSuccessful()
        ->assertJsonPath('payables.posted_source_balance', '70000.00')->assertJsonPath('payables.ledger_balance', '70000.00')
        ->assertJsonPath('payables.variance', '0.00')->assertJsonPath('balances_agree', true);
    Sanctum::actingAs($demo->outsider, ['general-ledger:read']);
    $this->getJson('/api/v1/general-ledger/controls?as_of='.SupplierPayablesDemo::PAYMENT_DATE)->assertSuccessful()
        ->assertJsonPath('payables.posted_source_balance', '0.00')->assertJsonPath('payables.ledger_balance', '0.00');
    expect($readState())->toBe($posted);
    Http::assertNothingSent();
});

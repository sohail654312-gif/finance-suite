<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\Admin\Resources\Vendors\VendorResource;
use App\Filament\App\Resources\Customers\CustomerResource;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Services\ApprovalService;
use App\Services\ApprovalSourceLock;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\InvoicePostingService;
use App\Services\NativeControlReconciliationService;
use App\Services\PaymentPostingService;
use App\Services\PostingReversalService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->payableTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->payableOwner = $owner->fresh();
    $this->actingAs($this->payableOwner);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->payableTeam);
    $this->payableExpense = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 5100)->sole();
    $vendor = Vendor::factory()->create(['team_id' => $this->payableTeam->getKey()]);
    $this->nativeBill = Bill::factory()->create(['team_id' => $this->payableTeam->getKey(), 'vendor_id' => $vendor->getKey(),
        'bill_date' => '2026-06-01', 'due_date' => '2026-07-01', 'total_amount' => '0.00', 'status' => 'open']);
    $this->nativeBillLine = $this->nativeBill->items()->create([
        'account_id' => $this->payableExpense->getKey(), 'description' => 'Actual supplier service', 'quantity' => 1, 'unit_price' => '60.15',
    ]);
    $this->nativeBill->refresh();
});

it('completes real native invoice receipt bill and payment postings with independently reconciled controls', function (): void {
    $account = fn (int $code) => Account::where('team_id', $this->payableTeam->getKey())->where('account_number', $code)->sole();
    $opening = JournalEntry::factory()->create(['team_id' => $this->payableTeam->getKey(), 'user_id' => $this->payableOwner->getKey(),
        'entry_date' => '2026-06-01', 'entry_type' => 'general', 'cash_flow_activity' => 'financing']);
    $opening->lines()->create(['account_id' => $account(1000)->getKey(), 'debit_amount' => '1000.00', 'credit_amount' => '0.00']);
    $opening->lines()->create(['account_id' => $account(3000)->getKey(), 'credit_amount' => '1000.00', 'debit_amount' => '0.00']);
    $opening->post();
    $customer = Customer::factory()->create(['team_id' => $this->payableTeam->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $this->payableTeam->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-06-01', 'total_amount' => '240.25']);
    app(InvoicePostingService::class)->post($invoice);
    $receipt = Payment::create(['team_id' => $this->payableTeam->getKey(), 'invoice_id' => $invoice->getKey(),
        'payment_date' => '2026-06-02', 'payment_amount' => '100.10']);
    app(PaymentPostingService::class)->post($receipt);
    app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    app(BillPaymentPostingService::class)->post($payment);

    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    expect($control['receivables'])->toMatchArray(['ledger_balance' => '140.15', 'posted_source_balance' => '140.15', 'variance' => '0.00'])
        ->and($control['payables'])->toMatchArray(['ledger_balance' => '20.15', 'posted_source_balance' => '20.15', 'variance' => '0.00'])
        ->and($control['cash_ledger_balance'])->toBe('1060.10')->and($control['balances_agree'])->toBeTrue()
        ->and(array_sum($control['pending_postings']))->toBe(0)
        ->and($this->nativeBill->fresh()->amount_due)->toBe('20.15')
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(5);
    $assets = bcadd($account(1000)->balance, $account(1100)->balance, 2);
    $income = bcsub($account(4000)->balance, $account(5100)->balance, 2);
    $liabilitiesAndEquity = bcadd($account(2000)->balance, bcadd($account(3000)->balance, $income, 2), 2);
    expect($assets)->toBe('1200.25')->and($liabilitiesAndEquity)->toBe($assets)
        ->and($income)->toBe('180.10')
        ->and(bcadd($assets, $account(5100)->balance, 2))->toBe('1260.40')
        ->and(bcadd($account(2000)->balance, bcadd($account(3000)->balance, $account(4000)->balance, 2), 2))->toBe('1260.40');
    $earlier = app(NativeControlReconciliationService::class)->snapshot('2026-06-01');
    expect($earlier['receivables']['ledger_balance'])->toBe('240.25')
        ->and($earlier['payables']['ledger_balance'])->toBe('60.15')->and($earlier['cash_ledger_balance'])->toBe('1000.00');
    $reports = app(FinancialStatementService::class);
    $profit = $reports->profitAndLoss(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02'));
    $balanceSheet = $reports->balanceSheet(Carbon::parse('2026-06-02'));
    expect($profit['revenue']['total'])->toBe('240.25')->and($profit['expenses']['total'])->toBe('60.15')
        ->and($profit['net_income'])->toBe('180.10')
        ->and($balanceSheet['assets']['total'])->toBe('1200.25')->and($balanceSheet['liabilities']['total'])->toBe('20.15')
        ->and($balanceSheet['total_liabilities_and_equity'])->toBe('1200.25');
    $ledger = app(GeneralLedgerService::class);
    $trial = $ledger->getTrialBalance('2026-06-02');
    $sum = fn (string $field): string => $trial->reduce(fn (string $total, array $row): string => bcadd($total, $row[$field], 2), '0.00');
    expect($sum('debit'))->toBe('1260.40')->and($sum('credit'))->toBe('1260.40');
    DB::table('accounts')->where('id', $account(1000)->getKey())->update(['balance' => '999999.99']);
    $earlierTrial = $ledger->getTrialBalance('2026-06-01')->keyBy('account_id');
    expect($earlierTrial[$account(1000)->getKey()]['debit'])->toBe('1000.00')
        ->and($earlierTrial[$account(1100)->getKey()]['debit'])->toBe('240.25')
        ->and($earlierTrial[$account(2000)->getKey()]['credit'])->toBe('60.15');
    $period = $ledger->getAccountBalances('2026-06-02', '2026-06-02')->keyBy('account_id');
    expect($period[$account(1000)->getKey()]['balance'])->toBe('60.10')
        ->and($period[$account(2000)->getKey()]['balance'])->toBe('-40.00');
    $cashFlow = $reports->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02'));
    expect($cashFlow['operating_activities'])->toMatchArray(['cash_receipts' => '100.10', 'cash_payments' => '40.00', 'net_cash_from_operations' => '60.10'])
        ->and($cashFlow['financing_activities']['net_cash_from_financing'])->toBe('1000.00')
        ->and($cashFlow['beginning_cash'])->toBe('0.00')->and($cashFlow['ending_cash'])->toBe('1060.10')
        ->and($cashFlow['net_change_in_cash'])->toBe('1060.10')->and($cashFlow['classification_complete'])->toBeTrue()
        ->and($cashFlow['reconciliation_variance'])->toBe('0.00');
});

it('posts each payable once using persisted facts despite stale callers and retries', function (): void {
    $stale = $this->nativeBill->fresh();
    $stale->total_amount = '999.99';
    $first = app(BillPostingService::class)->post($stale);
    $again = app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    $stalePayment = $payment->fresh();
    $paymentJournal = app(BillPaymentPostingService::class)->post($payment);
    $stalePayment->amount = '999.99';
    $retried = app(BillPaymentPostingService::class)->post($stalePayment);
    expect($first->getKey())->toBe($again->getKey())->and($paymentJournal->getKey())->toBe($retried->getKey())
        ->and(JournalEntry::count())->toBe(2)
        ->and($first->lines()->where('credit_amount', '>', 0)->sole()->credit_amount)->toBe('60.15')
        ->and($retried->lines()->where('debit_amount', '>', 0)->sole()->debit_amount)->toBe('40.00');
});

it('rejects an invalid persisted supplier payment journal on retry without changing AP or ledger', function (string $link): void {
    $billJournal = app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    $service = app(BillPaymentPostingService::class);
    $original = $service->post($payment);
    $payment->load('journalEntry');

    if ($link === 'wrong reference') {
        $invalidJournal = $billJournal;
    } elseif ($link === 'unposted') {
        $invalidJournal = JournalEntry::factory()->create(['team_id' => $this->payableTeam->getKey(),
            'entry_date' => '2026-06-02', 'reference_number' => $original->reference_number]);
    } else {
        $foreignOwner = User::factory()->create();
        $foreignTeam = app(TeamManagementService::class)->createPersonalTeamForUser($foreignOwner);
        $this->actingAs($foreignOwner->fresh());
        $debit = Account::factory()->create(['team_id' => $foreignTeam->getKey(), 'normal_balance' => 'debit']);
        $credit = Account::factory()->create(['team_id' => $foreignTeam->getKey(), 'normal_balance' => 'credit']);
        $invalidJournal = JournalEntry::factory()->create(['team_id' => $foreignTeam->getKey(),
            'entry_date' => '2026-06-02', 'reference_number' => $original->reference_number]);
        $invalidJournal->lines()->createMany([
            ['account_id' => $debit->getKey(), 'debit_amount' => '40.00', 'credit_amount' => '0.00'],
            ['account_id' => $credit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '40.00'],
        ]);
        $invalidJournal->post();
        $this->actingAs($this->payableOwner);
    }
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update(['journal_entry_id' => $invalidJournal->getKey()]);
    $readState = fn (): array => [
        $payment->fresh()->getRawOriginal(), $this->nativeBill->fresh()->getRawOriginal(),
        JournalEntry::count(), JournalEntryLine::count(),
        Account::query()->orderBy('id')->pluck('balance', 'id')->all(),
        app(NativeControlReconciliationService::class)->snapshot('2026-06-02'),
    ];
    $before = $readState();

    expect(fn () => $service->post($payment))->toThrow(DomainException::class, 'Bill payment linked to an invalid journal entry.');
    expect($payment->journalEntry->getKey())->toBe($original->getKey())
        ->and($readState())->toBe($before);
})->with(['wrong reference', 'unposted', 'foreign posted']);

it('blocks generic reversal of a posted native supplier payment without changing its settlement or ledger', function (string $entryPoint): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '60.15']);
    $journal = app(BillPaymentPostingService::class)->post($payment);
    $legacyReceipt = null;
    if ($entryPoint === 'legacy receipt service') {
        $invoice = Invoice::factory()->create(['team_id' => $this->payableTeam->getKey()]);
        $legacyReceipt = Payment::create(['team_id' => $this->payableTeam->getKey(), 'invoice_id' => $invoice->getKey(),
            'payment_date' => '2026-06-02', 'payment_amount' => '60.15']);
        $legacyReceipt->forceFill(['journal_entry_id' => $journal->getKey()])->save();
    }

    $asOf = today()->toDateString();
    $control = app(NativeControlReconciliationService::class);
    $before = fn (): array => [
        $control->snapshot($asOf),
        $this->nativeBill->fresh()->getRawOriginal(),
        $payment->fresh()->getRawOriginal(),
        $journal->fresh()->getRawOriginal(),
        JournalEntry::count(),
        JournalEntryLine::count(),
    ];
    expect($this->nativeBill->fresh()->amount_due)->toBe('0.00')
        ->and($control->snapshot($asOf)['balances_agree'])->toBeTrue();
    $snapshot = $before();
    $message = 'Supplier-payment journals require a controlled accounts payable correction.';

    if ($entryPoint === 'legacy receipt service') {
        expect(fn () => app(PostingReversalService::class)->reversePayment($legacyReceipt))->toThrow(DomainException::class, $message);
        expect($legacyReceipt->fresh()->journal_entry_id)->toBe($journal->getKey());
    } elseif ($entryPoint === 'journal table') {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant(null);
        Livewire::test(ListJournalEntries::class)->callTableAction('reverse', $journal)
            ->assertNotified(FilamentNotification::make()->title('Error reversing journal entry')->body($message)->danger());
    } elseif ($entryPoint === 'other tenant') {
        $outsider = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($outsider);
        $this->actingAs($outsider->fresh());
        expect(fn () => $journal->reverse())->toThrow(HttpException::class);
        $this->actingAs($this->payableOwner);
    } else {
        $journal->reference_number = 'Stale caller reference';
        expect(fn () => $journal->reverse())->toThrow(DomainException::class, $message);
    }

    expect($journal->reversal()->exists())->toBeFalse()->and($before())->toBe($snapshot);
})->with(['direct journal', 'legacy receipt service', 'journal table', 'other tenant']);

it('allows an ordinary journal reversal with a supplier-payment-like reference and no payment link', function (): void {
    $cash = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 1000)->sole();
    $journal = JournalEntry::factory()->create(['team_id' => $this->payableTeam->getKey(),
        'entry_type' => 'general', 'entry_date' => today(), 'reference_number' => 'bill-payment:42']);
    $journal->lines()->createMany([
        ['account_id' => $this->payableExpense->getKey(), 'debit_amount' => '12.34', 'credit_amount' => '0.00'],
        ['account_id' => $cash->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '12.34'],
    ]);
    $journal->post();
    $journal->reverse();
    expect($journal->reversal()->sole()->is_posted)->toBeTrue()
        ->and($this->payableExpense->fresh()->balance)->toBe('0.00')
        ->and($cash->fresh()->balance)->toBe('0.00');
});

it('rejects incomplete or inconsistent source bills atomically', function (string $change): void {
    match ($change) {
        'header' => DB::table('bills')->where('bill_id', $this->nativeBill->getKey())->update(['total_amount' => '60.16']),
        'account' => $this->nativeBillLine->update(['account_id' => null]),
        'draft' => $this->nativeBill->update(['status' => 'draft']),
        'tax' => DB::table('bills')->where('bill_id', $this->nativeBill->getKey())->update(['tax_amount' => '1.00', 'total_amount' => '61.15']),
    };
    expect(fn () => app(BillPostingService::class)->post($this->nativeBill))->toThrow(DomainException::class);
    expect($this->nativeBill->fresh()->journal_entry_id)->toBeNull()->and(JournalEntry::count())->toBe(0)
        ->and(Account::where('team_id', $this->payableTeam->getKey())->where('balance', '!=', 0)->count())->toBe(0);
})->with(['header', 'account', 'draft', 'tax']);

it('keeps recorded supplier cash pending if the cash control is deactivated before posting', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    $cash = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 1000)->sole();
    $cash->update(['is_active' => false]);

    expect(fn () => app(BillPaymentPostingService::class)->post($payment))
        ->toThrow(DomainException::class, 'Active cash (1000) and accounts payable (2000) controls are required.');
    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    expect($payment->fresh()->journal_entry_id)->toBeNull()
        ->and($this->nativeBill->fresh()->amount_due)->toBe('20.15')
        ->and(JournalEntry::count())->toBe(1)
        ->and($control['pending_postings']['bill_payments'])->toBe(1)
        ->and($control['payables'])->toMatchArray(['ledger_balance' => '60.15', 'posted_source_balance' => '60.15', 'variance' => '0.00'])
        ->and($control['cash_ledger_balance'])->toBe('0.00');
});

it('keeps recorded supplier cash pending when its payment date predates the posted bill', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-05-31', 'amount' => '40.00']);
    $control = app(NativeControlReconciliationService::class);
    $before = $control->snapshot('2026-06-02');
    $billState = $this->nativeBill->fresh()->getRawOriginal();

    expect(fn () => app(BillPaymentPostingService::class)->post($payment))
        ->toThrow(DomainException::class, 'Bill payment posting date cannot precede the source bill.');
    expect($payment->fresh()->journal_entry_id)->toBeNull()
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($billState)
        ->and(JournalEntry::count())->toBe(1)
        ->and($before['pending_postings']['bill_payments'])->toBe(1)
        ->and($before['payables'])->toMatchArray(['ledger_balance' => '60.15', 'posted_source_balance' => '60.15', 'variance' => '0.00'])
        ->and($control->snapshot('2026-06-02'))->toBe($before);
});

it('requires posting the source bill before its cash payment', function (): void {
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(DomainException::class, 'Post the source bill');
    expect(JournalEntry::count())->toBe(0)->and($payment->fresh()->journal_entry_id)->toBeNull();
});

it('enforces configured source approval before creating any payable journal', function (): void {
    Notification::fake();
    setPermissionsTeamId($this->payableTeam->getKey());
    Role::findOrCreate('manager', 'web');
    $checker = User::factory()->create(['current_team_id' => $this->payableTeam->getKey()]);
    $this->payableTeam->users()->attach($checker, ['role' => 'accountant']);
    $checker->assignRole('manager');
    ApprovalRule::create(['team_id' => $this->payableTeam->getKey(), 'approvable_type' => 'Bill',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $this->nativeBill->submitForApproval();
    expect(fn () => app(BillPostingService::class)->post($this->nativeBill))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(0);
    app(ApprovalService::class)->approve($this->nativeBill->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $checker);
    expect(app(BillPostingService::class)->post($this->nativeBill)->is_posted)->toBeTrue();
});

it('protects posted payable headers and cash rows through eventless mutations', function (string $source, string $operation): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    app(BillPaymentPostingService::class)->post($payment);
    $record = $source === 'bill' ? $this->nativeBill->fresh() : $payment->fresh();
    if (str_starts_with($operation, 'save')) {
        $record->{$source === 'bill' ? 'total_amount' : 'amount'} = '1.00';
    }
    expect(fn () => $record->{$operation}())->toThrow(DomainException::class);
    expect($this->nativeBill->fresh()->total_amount)->toBe('60.15')->and($payment->fresh()->amount)->toBe('40.00')
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(2);
})->with(['bill', 'payment'])->with(['save', 'saveQuietly', 'saveOrIgnore', 'delete', 'deleteQuietly']);

it('protects posted source lines and permits ordinary payable notes', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $line = $this->nativeBillLine->fresh();
    $line->unit_price = '1.00';
    expect(fn () => $line->saveQuietly())->toThrow(DomainException::class);
    expect(fn () => $this->nativeBillLine->fresh()->deleteQuietly())->toThrow(DomainException::class);
    expect(fn () => $this->nativeBill->fresh()->forceDelete())->toThrow(DomainException::class);
    $this->nativeBill->fresh()->update(['notes' => 'Reviewed posted source']);
    expect($this->nativeBill->fresh()->notes)->toBe('Reviewed posted source');
});

it('rejects forged posting links and foreign selected teams', function (): void {
    $bill = $this->nativeBill->fresh();
    $bill->forceFill(['journal_entry_id' => 999999]);
    expect(fn () => $bill->saveQuietly())->toThrow(DomainException::class);
    $outsider = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($outsider);
    $this->actingAs($outsider->fresh());
    try {
        app(BillPostingService::class)->post($this->nativeBill);
        test()->fail('Foreign team posting must be denied.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
    expect(JournalEntry::count())->toBe(0);
});

it('preserves posted payable source history when deleting the vendor without any settlements', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $vendor = Vendor::findOrFail($this->nativeBill->vendor_id);
    expect($vendor->hasBillPaymentHistory())->toBeFalse()->and($vendor->hasCreditAllocationHistory())->toBeFalse()
        ->and($vendor->hasPostedBillHistory())->toBeTrue()->and(VendorResource::canDelete($vendor))->toBeFalse()
        ->and(fn () => $vendor->deleteQuietly())->toThrow(DomainException::class);
    $vendor->update(['name' => 'Reviewed supplier']);
    expect($this->nativeBill->fresh()->journalEntry->is_posted)->toBeTrue()
        ->and($vendor->fresh()->name)->toBe('Reviewed supplier');
});

it('preserves posted invoice source history when deleting its customer', function (): void {
    $customer = Customer::factory()->create(['team_id' => $this->payableTeam->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $this->payableTeam->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-06-01', 'total_amount' => '240.25']);
    app(InvoicePostingService::class)->post($invoice);
    expect($customer->hasCreditApplicationHistory())->toBeFalse()->and($customer->hasPostedReceivableHistory())->toBeTrue()
        ->and(CustomerResource::canDelete($customer))->toBeFalse()
        ->and(fn () => $customer->deleteQuietly())->toThrow(DomainException::class);
    $customer->update(['customer_city' => 'Reviewed city']);
    expect($invoice->fresh()->journalEntry->is_posted)->toBeTrue()
        ->and($customer->fresh()->customer_city)->toBe('Reviewed city');
});

it('reports a one cent control discrepancy rather than accepting a caller supplied balance', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $entry = JournalEntry::factory()->create(['team_id' => $this->payableTeam->getKey(), 'user_id' => $this->payableOwner->getKey(),
        'entry_date' => '2026-06-02', 'entry_type' => 'general']);
    $ap = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 2000)->sole();
    $entry->lines()->create(['account_id' => $this->payableExpense->getKey(), 'debit_amount' => '0.01', 'credit_amount' => '0.00']);
    $entry->lines()->create(['account_id' => $ap->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '0.01']);
    $entry->post();
    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    expect($control['payables'])->toMatchArray(['ledger_balance' => '60.16', 'posted_source_balance' => '60.15', 'variance' => '0.01'])
        ->and($control['balances_agree'])->toBeFalse();
});

it('keeps unposted supplier cash separate from posted source balances', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    expect($control['payables'])->toMatchArray(['ledger_balance' => '60.15', 'posted_source_balance' => '60.15', 'variance' => '0.00'])
        ->and($control['pending_postings']['bill_payments'])->toBe(1)->and($control['cash_ledger_balance'])->toBe('0.00');
});

it('does not report configured controls when a required control account is inactive', function (): void {
    Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 1100)->sole()->update(['is_active' => false]);
    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    expect($control['controls_configured'])->toBeFalse()->and($control['balances_agree'])->toBeFalse();
});

it('includes a one cent cost of goods without double counting it as an operating expense', function (): void {
    $cogs = Account::factory()->create(['team_id' => $this->payableTeam->getKey(), 'user_id' => $this->payableOwner->getKey(),
        'account_type' => 'expense', 'normal_balance' => 'debit', 'account_name' => 'Cost of goods sold', 'balance' => '0.00', 'opening_balance' => '0.00']);
    $entry = JournalEntry::factory()->create(['team_id' => $this->payableTeam->getKey(), 'entry_date' => '2026-06-02']);
    $cash = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 1000)->sole();
    $entry->lines()->create(['account_id' => $cogs->getKey(), 'debit_amount' => '0.01', 'credit_amount' => '0.00']);
    $entry->lines()->create(['account_id' => $cash->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '0.01']);
    $entry->post();
    $report = app(FinancialStatementService::class)->profitAndLoss(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02'));
    expect($report['cost_of_goods_sold']['total'])->toBe('0.01')->and($report['cost_of_goods_sold']['accounts']->pluck('id')->all())->toBe([$cogs->getKey()])
        ->and($report['expenses']['total'])->toBe('0.00')->and($report['net_income'])->toBe('-0.01');
});

it('renders posted report currency using the persisted date specific rate without fetching live quotes', function (): void {
    Http::fake();
    $usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'is_default' => true]);
    $eur = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'EUR', 'is_default' => false]);
    ExchangeRate::create(['from_currency_id' => $usd->getKey(), 'to_currency_id' => $eur->getKey(), 'rate' => '0.90000000', 'date' => '2026-06-01']);
    ExchangeRate::create(['from_currency_id' => $usd->getKey(), 'to_currency_id' => $eur->getKey(), 'rate' => '1.50000000', 'date' => '2026-06-03']);
    app(BillPostingService::class)->post($this->nativeBill);
    $rows = app(GeneralLedgerService::class)->getTrialBalance('2026-06-02', $eur)->keyBy('account_id');
    $ap = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 2000)->sole();
    expect($rows[$this->payableExpense->getKey()]['debit'])->toBe('54.14')
        ->and($rows[$ap->getKey()]['credit'])->toBe('54.14')->and($rows[$ap->getKey()]['currency'])->toBe('EUR');
    Http::assertNothingSent();
});

it('rejects fabricated currency conversion when the source or historical quote is missing', function (string $missing): void {
    Http::fake();
    $usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'is_default' => $missing !== 'source']);
    $eur = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'EUR', 'is_default' => false]);
    ExchangeRate::create(['from_currency_id' => $usd->getKey(), 'to_currency_id' => $eur->getKey(), 'rate' => '0.90000000', 'date' => '2026-06-03']);
    app(BillPostingService::class)->post($this->nativeBill);
    expect(fn () => app(GeneralLedgerService::class)->getTrialBalance('2026-06-02', $eur))->toThrow(DomainException::class,
        $missing === 'source' ? 'explicit source currency' : 'on or before the report date');
    Http::assertNothingSent();
})->with(['source', 'quote']);

it('reports the posted receipt through the scoped balances API without exposing another workspace', function (): void {
    Http::preventStrayRequests();
    $customer = Customer::factory()->create(['team_id' => $this->payableTeam->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $this->payableTeam->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-06-01', 'total_amount' => '240.25']);
    app(InvoicePostingService::class)->post($invoice);
    $receipt = Payment::create(['team_id' => $this->payableTeam->getKey(), 'invoice_id' => $invoice->getKey(),
        'payment_date' => '2026-06-02', 'payment_amount' => '100.10']);
    $posted = app(PaymentPostingService::class)->post($receipt);
    expect(app(PaymentPostingService::class)->post($receipt)->getKey())->toBe($posted->getKey());
    $cash = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 1000)->sole();
    $ar = Account::where('team_id', $this->payableTeam->getKey())->where('account_number', 1100)->sole();

    $balances = '/api/v1/general-ledger/balances';
    $period = '?start_date=2026-06-02&end_date=2026-06-02';
    Sanctum::actingAs($this->payableOwner, ['general-ledger:read']);
    $this->getJson($balances.$period)->assertOk()
        ->assertJsonFragment(['account_id' => $cash->getKey(), 'balance' => '100.10'])
        ->assertJsonFragment(['account_id' => $ar->getKey(), 'balance' => '-100.10']);
    $this->getJson($balances.'?start_date=2026-06-02&end_date=2026-06-01')->assertUnprocessable();
    $this->getJson($balances.$period.'&team_id='.$this->payableTeam->getKey())->assertUnprocessable();
    $this->getJson('/api/v1/general-ledger/controls?as_of=2026-06-02')->assertOk()
        ->assertJsonPath('receivables.ledger_balance', '140.15')
        ->assertJsonPath('receivables.posted_source_balance', '140.15')
        ->assertJsonPath('receivables.variance', '0.00');

    $outsider = User::factory()->create();
    $foreign = app(TeamManagementService::class)->createPersonalTeamForUser($outsider);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($foreign);
    Sanctum::actingAs($outsider->fresh(), ['general-ledger:read']);
    $this->getJson($balances.$period)->assertOk()
        ->assertJsonMissing(['account_id' => $cash->getKey()])->assertJsonMissing(['account_id' => $ar->getKey()]);
    $this->getJson('/api/v1/general-ledger/controls?as_of=2026-06-02')->assertOk()
        ->assertJsonPath('receivables.ledger_balance', '0.00');
    expect(JournalEntry::query()->count())->toBe(2)->and($receipt->fresh()->journal_entry_id)->toBe($posted->getKey());
    Http::assertNothingSent();
});

it('leaves cash and the AP ledger unchanged by a supported supplier credit allocation and discloses the report limitation', function (): void {
    $this->travelTo(Carbon::parse('2026-06-02 10:00:00'));
    $billPosting = app(BillPostingService::class);
    $journal = $billPosting->post($this->nativeBill);
    expect(fn () => $billPosting->submitJournalForApproval($this->nativeBill))->toThrow(DomainException::class, 'Bill is already posted.');
    expect($billPosting->post($this->nativeBill)->getKey())->toBe($journal->getKey());
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    app(BillPaymentPostingService::class)->post($payment);

    $credit = VendorCredit::create(['team_id' => $this->payableTeam->getKey(), 'vendor_id' => $this->nativeBill->vendor_id,
        'credit_date' => '2026-06-02', 'total_amount' => '15.02']);
    $credit->applyToBill($this->nativeBill->getKey(), '15.01');
    expect($credit->applications()->sole()->amount_applied)->toBe('15.01')
        ->and($credit->amount_remaining)->toBe('0.01')
        ->and($this->nativeBill->fresh()->amount_due)->toBe('5.14')
        ->and($this->nativeBill->fresh()->amount_paid)->toBe('40.00');

    $read = fn (): array => app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    $before = $read();
    expect($before['payables'])->toMatchArray(['ledger_balance' => '20.15', 'posted_source_balance' => '20.15',
        'variance' => '0.00', 'unsupported_credit_applications' => 1])
        ->and($before['cash_ledger_balance'])->toBe('-40.00')
        ->and($before['balances_agree'])->toBeFalse();
    expect(fn () => $credit->applyToBill($this->nativeBill->getKey(), '0.02'))->toThrow(DomainException::class);
    expect($credit->applications()->count())->toBe(1)->and($read())->toBe($before)
        ->and($this->nativeBill->fresh()->amount_due)->toBe('5.14')
        ->and(JournalEntry::query()->count())->toBe(2);
});

it('rolls back the current synthetic bill journal and expense balances if posting linkage cannot be persisted', function (): void {
    Http::preventStrayRequests();
    $balance = fn (): array => Account::where('team_id', $this->payableTeam->getKey())->orderBy('id')->pluck('balance', 'id')->all();
    $billBefore = $this->nativeBill->fresh()->getRawOriginal();
    $balancesBefore = $balance();
    $lineBefore = $this->nativeBillLine->fresh()->getRawOriginal();
    Bill::updating(static fn (Bill $bill): ?bool => $bill->isDirty('journal_entry_id') ? false : null);

    expect(fn () => app(BillPostingService::class)->post($this->nativeBill))
        ->toThrow(DomainException::class, 'ledger link could not be persisted')
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($billBefore)
        ->and($this->nativeBillLine->fresh()->getRawOriginal())->toBe($lineBefore)
        ->and($balance())->toBe($balancesBefore)
        ->and(JournalEntry::count())->toBe(0)
        ->and(JournalEntryLine::count())->toBe(0);
    Http::assertNothingSent();
});

it('does not link an unfinished journal to a changed or unchanged synthetic payable record', function (bool $unsavedFormEdit): void {
    Http::preventStrayRequests();
    $before = $this->nativeBill->fresh()->getRawOriginal();
    $draft = JournalEntry::factory()->create([
        'team_id' => $this->payableTeam->getKey(), 'user_id' => $this->payableOwner->getKey(),
        'reference_number' => 'bill:'.$this->nativeBill->getKey(), 'entry_type' => 'general',
    ]);
    if ($unsavedFormEdit) {
        $this->nativeBill->notes = 'Synthetic uncommitted text';
    }
    expect(fn () => $this->nativeBill->recordLedgerPosting($draft))
        ->toThrow(DomainException::class, $unsavedFormEdit ? 'unchanged persisted payable source' : 'own posted journal')
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($before)
        ->and($draft->fresh()->is_posted)->toBeFalse()
        ->and(JournalEntryLine::count())->toBe(0);
    Http::assertNothingSent();
})->with([true, false]);

it('keeps a synthetic bill draft unapproved when its transition to open cannot be saved', function (): void {
    Http::preventStrayRequests();
    $this->nativeBill->update(['status' => 'draft', 'approval_status' => 'pending']);
    $before = $this->nativeBill->fresh()->getRawOriginal();
    Bill::updating(static fn (Bill $record): ?bool => $record->isDirty('status') && $record->status === 'open' ? false : null);

    expect(fn () => $this->nativeBill->approve())->toThrow(ApprovalDeniedException::class, 'approved bill could not be opened')
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('reports ordinary payable amounts and permits a draft-only local rejection without modifying settlement totals', function (): void {
    Http::preventStrayRequests();
    $this->nativeBill->update(['status' => 'draft', 'approval_status' => 'pending']);
    expect($this->nativeBill->approvalAmount())->toBe(60.15);
    $this->nativeBill->reject('Synthetic review note');
    $record = $this->nativeBill->fresh();
    expect($record->approval_status)->toBe('rejected')
        ->and($record->status)->toBe('draft')
        ->and($record->rejection_reason)->toBe('Synthetic review note')
        ->and($record->amount_paid)->toBe('0.00')
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps source evidence unchanged if a synthetic payment is started after its source has been removed', function (): void {
    Http::preventStrayRequests();
    $bill = Bill::factory()->create([
        'team_id' => $this->payableTeam->getKey(), 'vendor_id' => $this->nativeBill->vendor_id,
        'status' => 'draft', 'total_amount' => '10.00',
    ]);
    $bill->delete();
    $unsaved = new BillPayment([
        'bill_id' => $bill->getKey(), 'amount' => '5.00', 'payment_date' => '2026-06-02',
    ]);

    expect($unsaved->approvalAmount())->toBe(5.0)
        ->and($unsaved->delete())->toBeNull()
        ->and(fn () => $unsaved->save())->toThrow(DomainException::class, 'existing active bill')
        ->and(BillPayment::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('checks a synthetic recorded cash allocation before posting only its open bill', function (): void {
    Http::preventStrayRequests();
    $receipt = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '30.15']);
    $receiptBefore = $receipt->fresh()->getRawOriginal();
    $book = app(BillPostingService::class)->post($this->nativeBill);

    expect($book->is_posted)->toBeTrue()
        ->and($book->lines()->where('credit_amount', '>', 0)->sole()->credit_amount)->toBe('60.15')
        ->and($this->nativeBill->fresh()->amount_paid)->toBe('30.15')
        ->and($this->nativeBill->fresh()->amount_due)->toBe('30.00')
        ->and($receipt->fresh()->getRawOriginal())->toBe($receiptBefore)
        ->and($receipt->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
});

it('does not report an unrelated draft journal as a successful previous synthetic bill posting', function (): void {
    Http::preventStrayRequests();
    $posted = app(BillPostingService::class)->post($this->nativeBill);
    $unposted = JournalEntry::factory()->create([
        'team_id' => $this->payableTeam->getKey(), 'user_id' => $this->payableOwner->getKey(),
        'entry_date' => '2026-06-01', 'entry_type' => 'general',
        'reference_number' => 'bill:'.$this->nativeBill->getKey(),
    ]);
    // A synthetic imported link is evidence to review, not permission to post again.
    DB::table('bills')->where('bill_id', $this->nativeBill->getKey())->update(['journal_entry_id' => $unposted->getKey()]);
    $before = $this->nativeBill->fresh()->getRawOriginal();
    expect(fn () => app(BillPostingService::class)->post($this->nativeBill))
        ->toThrow(DomainException::class, 'Bill linked to an invalid journal entry')
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($before)
        ->and($posted->fresh()->is_posted)->toBeTrue()
        ->and($unposted->fresh()->is_posted)->toBeFalse()
        ->and(JournalEntry::count())->toBe(2);
    Http::assertNothingSent();
});

it('preserves a draft bill with inconsistent line evidence instead of creating a posted journal', function (string $change): void {
    Http::preventStrayRequests();
    match ($change) {
        'historical line amount' => DB::table('bill_items')->where('item_id', $this->nativeBillLine->getKey())->update(['amount' => '70.14']),
        'unreviewed line tax' => DB::table('bill_items')->where('item_id', $this->nativeBillLine->getKey())->update(['tax_amount' => '5.12']),
    };
    $billBefore = $this->nativeBill->fresh()->getRawOriginal();
    $lineBefore = $this->nativeBillLine->fresh()->getRawOriginal();
    expect(fn () => app(BillPostingService::class)->post($this->nativeBill))
        ->toThrow(DomainException::class, 'Bill lines must have exact consistent amounts and an explicit tax treatment')
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($billBefore)
        ->and($this->nativeBillLine->fresh()->getRawOriginal())->toBe($lineBefore)
        ->and(JournalEntry::count())->toBe(0)
        ->and($this->payableExpense->fresh()->balance)->toBe('0.00');
    Http::assertNothingSent();
})->with(['historical line amount', 'unreviewed line tax']);

it('prevents a posted supplier bill from silently gaining a soft-deletion timestamp', function (): void {
    app(BillPostingService::class)->post($this->nativeBill);
    $bill = $this->nativeBill->fresh();
    $before = $bill->getRawOriginal();
    $bill->forceFill(['deleted_at' => now()]);

    expect(fn () => $bill->saveQuietly())->toThrow(DomainException::class, 'Posted payable history cannot be deleted.')
        ->and($this->nativeBill->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::query()->where('is_posted', true)->count())->toBe(1);
});

it('keeps an unposted bill unchanged when its vendor cannot be verified', function (): void {
    $vendor = Vendor::findOrFail($this->nativeBill->vendor_id);
    $scopes = $vendor->getAllGlobalScopes();
    try {
        Vendor::addGlobalScope('unavailableVendor', fn ($query) => $query->whereKeyNot($vendor->getKey()));
        expect(fn () => app(BillPostingService::class)->post($this->nativeBill))
            ->toThrow(DomainException::class, 'Bill vendor must belong to the posting team');
    } finally {
        $vendor->setAllGlobalScopes($scopes);
    }
    expect($this->nativeBill->fresh()->journal_entry_id)->toBeNull()->and(JournalEntry::count())->toBe(0);
});

it('refuses stale supplier payment references without changing the source or any ledger', function (string $operation): void {
    $opening = app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '11.20']);
    $otherBill = Bill::factory()->create(['team_id' => $this->payableTeam->getKey(),
        'vendor_id' => $this->nativeBill->vendor_id, 'status' => 'open']);
    $reads = 0;
    BillPayment::retrieved(function (BillPayment $row) use ($payment, $otherBill, $operation, &$reads): void {
        if (array_key_exists($row->getKeyName(), $row->getAttributes())
            && $row->is($payment) && ++$reads === ($operation === 'review' ? 1 : 2)) {
            // Simulate a mismatched read on the locked model; never edit the stored payment.
            $row->bill_id = $otherBill->getKey();
        }
    });

    if ($operation === 'review') {
        expect(fn () => DB::transaction(fn () => app(ApprovalSourceLock::class)->acquire($payment)))
            ->toThrow(ApprovalDeniedException::class, 'Payment source changed; reload before reviewing it');
    } else {
        expect(fn () => app(BillPaymentPostingService::class)->post($payment))
            ->toThrow(DomainException::class, 'Bill payment source changed; reload before posting');
    }
    expect((int) $payment->fresh()->bill_id)->toBe((int) $this->nativeBill->getKey())
        ->and($payment->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()->sole()->getKey())->toBe($opening->getKey());
})->with(['review', 'posting']);

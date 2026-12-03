<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\Admin\Resources\Vendors\VendorResource;
use App\Filament\App\Resources\Customers\CustomerResource;
use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\BankStatement;
use App\Models\Bill;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalService;
use App\Services\BankStatementImportService;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\InvoicePostingService;
use App\Services\NativeControlReconciliationService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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
        'entry_date' => '2026-06-01', 'entry_type' => 'general']);
    $opening->lines()->create(['account_id' => $account(1000)->getKey(), 'debit_amount' => '1000.00', 'credit_amount' => '0.00']);
    $opening->lines()->create(['account_id' => $account(3000)->getKey(), 'credit_amount' => '1000.00', 'debit_amount' => '0.00']);
    $opening->post();
    $customer = Customer::factory()->create(['team_id' => $this->payableTeam->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $this->payableTeam->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-06-01', 'total_amount' => '240.25']);
    app(InvoicePostingService::class)->post($invoice);
    $receipt = Payment::create(['team_id' => $this->payableTeam->getKey(), 'invoice_id' => $invoice->getKey(),
        'payment_date' => '2026-06-02', 'payment_amount' => '100.10']);
    $receiptJournal = app(PaymentPostingService::class)->post($receipt);
    app(BillPostingService::class)->post($this->nativeBill);
    $payment = $this->nativeBill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '40.00']);
    $paymentJournal = app(BillPaymentPostingService::class)->post($payment);

    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-02');
    expect($control['receivables'])->toMatchArray(['ledger_balance' => '140.15', 'posted_source_balance' => '140.15', 'variance' => '0.00'])
        ->and($control['payables'])->toMatchArray(['ledger_balance' => '20.15', 'posted_source_balance' => '20.15', 'variance' => '0.00'])
        ->and($control['cash_ledger_balance'])->toBe('1060.10')->and($control['balances_agree'])->toBeTrue()
        ->and(array_sum($control['pending_postings']))->toBe(0)
        ->and($this->nativeBill->fresh()->amount_due)->toBe('20.15')
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(5);
    $statement = BankStatement::factory()->create([
        'team_id' => $this->payableTeam->getKey(),
        'account_id' => $account(1000)->getKey(),
        'statement_date' => '2026-06-02',
        'total_credits' => '100.10',
        'total_debits' => '40.00',
        'ending_balance' => '1060.10',
    ]);
    $csv = tmpfile();
    if ($csv === false) {
        throw new RuntimeException('Unable to create a temporary statement fixture.');
    }
    try {
        fwrite($csv, "Date,Description,Amount\n"
            ."2026-06-02,Golden Glass demo customer receipt,100.10\n"
            ."2026-06-02,Golden Glass demo supplier settlement,-40.00\n");
        fflush($csv);
        $path = stream_get_meta_data($csv)['uri'];
        $importer = app(BankStatementImportService::class);
        $rows = $importer->importFromCsv($path, $statement);
        expect($rows)->toHaveCount(2)
            ->and($importer->importFromCsv($path, $statement))->toBeEmpty()
            ->and($statement->transactions()->count())->toBe(2)
            ->and(JournalEntry::where('is_posted', true)->count())->toBe(5);
    } finally {
        fclose($csv);
    }

    $postedBankAmounts = collect([$receiptJournal, $paymentJournal])->map(
        function (JournalEntry $journal) use ($account): string {
            $line = $journal->lines()->where('account_id', $account(1000)->getKey())->sole();

            return bcsub($line->debit_amount, $line->credit_amount, 2);
        }
    );
    expect($rows->pluck('amount')->all())->toBe($postedBankAmounts->all())
        ->and($statement->ending_balance)->toBe($control['cash_ledger_balance']);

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

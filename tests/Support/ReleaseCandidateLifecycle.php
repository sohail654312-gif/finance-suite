<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\BankStatements\Pages\ListBankStatements;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Filament\App\Resources\Bills\RelationManagers\PaymentsRelationManager;
use App\Models\Account;
use App\Models\BankStatement;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\BankLedgerReconciliation;
use App\Services\BankStatementImportService;
use App\Services\BillPaymentPostingService;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\InvoicePostingService;
use App\Services\NativeControlReconciliationService;
use App\Services\PaymentPostingService;
use App\Services\SalesOrderService;
use Carbon\Carbon;
use DateTimeImmutable;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

final class ReleaseCandidateLifecycle
{
    /** @return array{team: int, reviewer: int, statement: int, payment: int} */
    public static function run(TestCase $test, bool $fromQuote = false): array
    {
        Http::preventStrayRequests();
        $test->travelTo(new DateTimeImmutable('2026-12-31T12:00:00Z'));
        $demo = SupplierPayablesDemo::seed(openingDate: '2026-11-30');
        $team = $demo->workspace;
        $owner = $demo->preparer;
        $reviewer = $demo->reviewer;
        $test->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant(null);
        $account = fn (int $number): Account => Account::query()->where('team_id', $team->getKey())->where('account_number', $number)->sole();
        $cash = $account(1000);
        $assets = $account(1500);
        $customer = Customer::factory()->create(['team_id' => $team->getKey(), 'customer_name' => 'Synthetic PKR customer']);
        $invoice = $fromQuote
            ? self::invoiceFromQuote($test, $customer, (int) $team->getKey())
            : Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
                'invoice_date' => '2026-12-01', 'total_amount' => '50000.37']);
        $invoiceJournal = app(InvoicePostingService::class)->post($invoice);
        $receipts = collect(['2026-12-02', '2026-12-03'])->map(function (string $date) use ($invoice, $team): JournalEntry {
            $receipt = Payment::create(['team_id' => $team->getKey(), 'invoice_id' => $invoice->getKey(),
                'payment_date' => $date, 'payment_amount' => '20000.11']);

            return app(PaymentPostingService::class)->post($receipt);
        });
        expect($invoice->fresh()->journal_entry_id)->toBe($invoiceJournal->getKey())
            ->and($receipts->every(fn (JournalEntry $entry): bool => $entry->is_posted && $entry->isBalanced()))->toBeTrue();

        $bill = Bill::factory()->create(['team_id' => $team->getKey(), 'vendor_id' => $demo->supplier->getKey(),
            'bill_date' => '2026-12-01', 'due_date' => '2026-12-31', 'total_amount' => '0.00', 'status' => 'draft']);
        $bill->items()->create(['account_id' => $demo->expense->getKey(), 'description' => 'Synthetic supplier services',
            'quantity' => 1, 'unit_price' => '100000.00']);
        $bill->refresh();
        Livewire::test(ListBills::class)->callTableAction('submitForApproval', $bill)->assertHasNoActionErrors();
        Livewire::test(ListBills::class)->callTableAction('postToLedger', $bill)->assertNotified('Bill posted to ledger');
        Livewire::test(ListBills::class)->callTableAction('recordPaymentForReview', $bill, data: [
            'payment_date' => '2026-12-04', 'amount' => '30000.17', 'payment_method' => 'cash', 'reference_number' => 'RC-AP-PAYMENT',
        ])->assertNotified('Supplier payment recorded for review');
        $payment = BillPayment::sole();
        $step = $payment->approvalRequest()->sole()->steps()->sole();
        $payments = fn () => Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $bill->fresh(), 'pageClass' => EditBill::class]);
        expect(fn () => app(ApprovalService::class)->approve($step, $owner))->toThrow(ApprovalDeniedException::class);
        $payments()->callTableAction('postToLedger', $payment)->assertNotified('Cannot post payment');
        expect($payment->fresh()->journal_entry_id)->toBeNull();

        $test->actingAs($reviewer);
        Livewire::test(PendingApprovals::class)->assertCanSeeTableRecords([$step])->callTableAction('approve', $step)->assertNotified('Step approved');
        $test->actingAs($owner);
        $payments()->callTableAction('postToLedger', $payment)->assertNotified('Supplier payment posted');
        $payment->refresh();
        $paymentJournal = $payment->journalEntry;
        expect($payment->requested_by)->toBe($owner->getKey())->and($payment->approved_by)->toBe($reviewer->getKey())
            ->and($step->fresh()->decided_by)->toBe($reviewer->getKey())
            ->and($bill->fresh()->amount_due)->toBe('69999.83')
            ->and($paymentJournal->isBalanced())->toBeTrue()
            ->and(app(BillPaymentPostingService::class)->post($payment)->getKey())->toBe($paymentJournal->getKey());

        $makeJournal = function (string $date, string $amount, string $ref) use ($team, $owner, $cash, $assets): JournalEntry {
            $entry = JournalEntry::factory()->create(['team_id' => $team->getKey(), 'user_id' => $owner->getKey(),
                'entry_date' => $date, 'entry_type' => 'general', 'cash_flow_activity' => 'investing', 'reference_number' => $ref]);
            $entry->lines()->createMany([
                ['account_id' => $assets->getKey(), 'debit_amount' => $amount, 'credit_amount' => '0.00'],
                ['account_id' => $cash->getKey(), 'debit_amount' => '0.00', 'credit_amount' => $amount],
            ]);

            return $entry;
        };
        $investment = $makeJournal('2026-12-05', '1200.12', 'RC-EQUIPMENT')->post();
        $makeJournal('2026-12-18', '999.00', 'RC-DRAFT');
        $afterCutoff = $makeJournal('2026-12-21', '50.00', 'RC-AFTER-CUTOFF')->post();
        $pendingAtClose = $makeJournal('2026-12-20', '10.00', 'RC-CLOSED-DRAFT');

        $statement = BankStatement::query()->create(['team_id' => $team->getKey(), 'account_id' => $cash->getKey(),
            'statement_date' => '2026-12-20', 'total_credits' => '40000.22', 'total_debits' => '30000.17',
            'ending_balance' => '110000.05', 'reconciled' => false]);
        $file = tempnam(sys_get_temp_dir(), 'synthetic-bank-');
        try {
            file_put_contents($file, "Date,Description,Amount\n2026-12-02,Bank receipt one,20000.11\n2026-12-03,Bank receipt two,20000.11\n2026-12-04,Bank supplier settlement,-30000.17\n");
            $importer = app(BankStatementImportService::class);
            $bankRows = $importer->importFromCsv($file, $statement);
            expect($bankRows)->toHaveCount(3)->and($importer->importFromCsv($file, $statement))->toHaveCount(0)
                ->and($bankRows->pluck('amount')->all())->toBe(['20000.11', '20000.11', '-30000.17']);
        } finally {
            unlink($file);
        }

        $state = fn (): array => collect([
            'bank_statements' => 'id', 'transactions' => 'transaction_id', 'journal_entries' => 'id', 'journal_entry_lines' => 'id',
            'accounts' => 'id', 'bills' => 'bill_id', 'bill_payments' => 'payment_id', 'approval_steps' => 'id', 'audit_logs' => 'id',
        ])->map(fn (string $key, string $table): array => DB::table($table)->orderBy($key)->get()->map(fn (object $row): array => (array) $row)->all())->all();
        $before = $state();
        $preview = TestAction::make('previewCorrection')->table($payment);
        $payments()->mountAction($preview)->fillForm(['effective_date' => '2026-12-20'])
            ->assertMountedActionModalSee('Preview only — not posted or approved.')
            ->assertMountedActionModalSee('69999.83')
            ->assertMountedActionModalSee('Transaction currency unrecorded');
        Filament::setTenant($team);
        Livewire::test(ListBankStatements::class)
            ->mountAction(TestAction::make('reviewPostedLedger')->table($statement))
            ->assertMountedActionModalSee('Balances agree after known uncleared movement.')
            ->assertMountedActionModalSee('108799.93')
            ->assertMountedActionModalSee('-1200.12')
            ->assertMountedActionModalSee('A zero unexplained difference is not an approval.');
        Filament::setTenant(null);
        expect($state())->toBe($before);

        $login = function (User $user, array $abilities = ['general-ledger:read']) use ($test): void {
            Auth::forgetGuards();
            $test->withToken($user->createToken('synthetic-rc-report', $abilities)->plainTextToken);
        };
        $gl = '/api/v1/general-ledger';
        $bankUrl = $gl.'/bank-reconciliation/'.$statement->getKey();
        $login($demo->outsider);
        $test->getJson($bankUrl)->assertNotFound();
        $login($reviewer, ['invoices:read']);
        $test->getJson($bankUrl)->assertForbidden();
        $login($reviewer);
        $bank = $test->getJson($bankUrl)->assertOk()
            ->assertJsonPath('currency', 'PKR')->assertJsonPath('balanced', true)
            ->assertJsonPath('period', ['start' => '2026-12-01', 'end' => '2026-12-20'])
            ->assertJsonPath('statement', ['opening_implied_by_statement' => '100000.00', 'credits' => '40000.22',
                'debits' => '30000.17', 'closing' => '110000.05'])
            ->assertJsonPath('ledger', ['opening_posted' => '100000.00', 'movement' => '8799.93', 'closing' => '108799.93'])
            ->assertJsonPath('cleared_movement', '10000.05')->assertJsonPath('uncleared_movement', '-1200.12')
            ->assertJsonPath('residual_variance', '0.00')->assertJsonPath('opening_variance', '0.00')
            ->assertJsonCount(3, 'matches')->assertJsonCount(1, 'uncleared_ledger')
            ->assertJsonPath('uncleared_ledger.0.journal_id', $investment->getKey())->json();
        expect(array_column(array_column($bank['matches'], 'ledger'), 'journal_id'))
            ->toBe([...$receipts->pluck('id')->all(), $paymentJournal->getKey()])
            ->and(array_column(array_column($bank['matches'], 'statement'), 'transaction_id'))->toBe($bankRows->pluck('transaction_id')->all())
            ->and(array_column(array_column($bank['matches'], 'ledger'), 'activity'))->toBe(['operating', 'operating', 'operating']);
        $test->getJson($bankUrl)->assertOk()->assertExactJson($bank);
        $test->getJson($gl.'/cash-flow?start_date=2026-12-01&end_date=2026-12-20')->assertOk()
            ->assertJsonPath('beginning_cash', $bank['ledger']['opening_posted'])->assertJsonPath('ending_cash', $bank['ledger']['closing'])
            ->assertJsonPath('operating_activities.net_cash_from_operations', '10000.05')
            ->assertJsonPath('investing_activities.net_cash_from_investing', '-1200.12')
            ->assertJsonPath('financing_activities.net_cash_from_financing', '0.00')
            ->assertJsonPath('reconciliation_variance', '0.00')->assertJsonPath('classification_complete', true);
        $test->getJson($gl.'/controls?as_of=2026-12-20')->assertOk()->assertJsonPath('balances_agree', true)
            ->assertJsonPath('receivables.ledger_balance', '10000.15')->assertJsonPath('receivables.posted_source_balance', '10000.15')
            ->assertJsonPath('payables.ledger_balance', '69999.83')->assertJsonPath('payables.posted_source_balance', '69999.83')
            ->assertJsonPath('cash_ledger_balance', '108799.93');
        $trial = collect($test->getJson($gl.'/trial-balance?date=2026-12-20')->assertOk()->json());
        foreach (['debit', 'credit'] as $side) {
            expect($trial->reduce(fn (string $sum, array $row): string => bcadd($sum, $row[$side], 2), '0.00'))->toBe('220000.20');
        }
        $reports = app(FinancialStatementService::class)->withTeam($team->getKey());
        $income = $reports->profitAndLoss(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-20'));
        $sheet = $reports->balanceSheet(Carbon::parse('2026-12-20'));
        expect($income['net_income'])->toBe('-49999.63')->and($sheet['assets']['total'])->toBe('120000.20')
            ->and($sheet['total_liabilities_and_equity'])->toBe('120000.20')
            ->and($state())->toBe($before)->and($afterCutoff->fresh()->is_posted)->toBeTrue();

        $team->update(['books_locked_before' => '2026-12-21']);
        $test->flushHeaders();
        Auth::forgetGuards();
        $test->actingAs($owner);
        expect(fn () => $pendingAtClose->post())->toThrow(DomainException::class, 'books are closed')
            ->and(fn () => $paymentJournal->update(['memo' => 'Synthetic revision']))->toThrow(DomainException::class, 'immutable')
            ->and($state())->toBe($before);

        return ['team' => $team->getKey(), 'reviewer' => $reviewer->getKey(), 'statement' => $statement->getKey(),
            'payment' => $payment->getKey()];
    }

    private static function invoiceFromQuote(TestCase $test, Customer $customer, int $teamId): Invoice
    {
        $test->travelTo(new DateTimeImmutable('2026-12-01T12:00:00Z'));
        $estimate = Estimate::create(['team_id' => $teamId,
            'customer_id' => $customer->getKey(), 'estimate_number' => 'SYN-QUOTE-01',
            'estimate_date' => '2026-12-01', 'status' => 'accepted',
            'subtotal_amount' => '50000.37', 'tax_amount' => '0.00', 'total_amount' => '50000.37']);
        foreach (['Glass and fittings' => '36000.21', 'Installation service' => '14000.16'] as $description => $amount) {
            $estimate->items()->create(['description' => $description, 'quantity' => 1,
                'unit_price' => $amount, 'amount' => $amount, 'tax_amount' => 0]);
        }
        $sales = app(SalesOrderService::class);
        $order = $sales->createFromEstimate($estimate);
        $invoice = $sales->convertToInvoice($order);
        expect($order->team_id)->toBe($teamId)
            ->and($invoice->team_id)->toBe($teamId)
            ->and($invoice->sales_order_id)->toBe($order->getKey())
            ->and($invoice->items()->count())->toBe(2)
            ->and($invoice->total_amount)->toBe('50000.37');
        expect(fn () => $sales->convertToInvoice($order))->toThrow(DomainException::class);
        $revenue = Account::query()->where('team_id', $teamId)->where('account_type', 'revenue')->firstOrFail();
        foreach ($invoice->items as $item) {
            $item->update(['account_id' => $revenue->getKey()]);
        }
        $test->travelTo(new DateTimeImmutable('2026-12-31T12:00:00Z'));

        return $invoice->refresh();
    }

    /** @param array{team: int, reviewer: int, statement: int, payment: int} $ids */
    public static function restoredEvidence(TestCase $test, array $ids): array
    {
        $test->flushHeaders();
        Auth::forgetGuards();
        $test->actingAs(User::query()->findOrFail($ids['reviewer']));
        $digests = [];
        // This helper inspects only the dedicated, entirely synthetic pilot database.
        foreach ([
            'invoices' => (new Invoice())->getKeyName(), 'payments' => 'payment_id', 'bills' => 'bill_id', 'bill_payments' => 'payment_id',
            'bank_statements' => 'id', 'transactions' => 'transaction_id', 'journal_entries' => 'id', 'journal_entry_lines' => 'id',
            'approval_requests' => 'id', 'approval_steps' => 'id', 'audit_logs' => 'id',
        ] as $table => $key) {
            $rows = DB::table($table)->orderBy($key)->get();
            $digests[$table] = ['count' => $rows->count(), 'sha256' => hash('sha256', $rows->toJson(JSON_THROW_ON_ERROR))];
        }
        $payment = BillPayment::query()->findOrFail($ids['payment']);
        $bill = $payment->bill;
        $reports = app(FinancialStatementService::class)->withTeam($ids['team']);
        $through = Carbon::parse('2026-12-20');

        // Compare serialized report values and exact cents, not Collection object identity.
        return json_decode(json_encode([
            'digests' => $digests,
            'links' => ['payment' => $payment->getKey(), 'bill' => $bill->getKey(), 'journal' => $payment->journal_entry_id,
                'recorder' => $payment->requested_by, 'reviewer' => $payment->approved_by],
            'bank' => app(BankLedgerReconciliation::class)->review($ids['statement']),
            'controls' => app(NativeControlReconciliationService::class)->snapshot('2026-12-20'),
            'trial' => app(GeneralLedgerService::class)->getTrialBalance('2026-12-20')->sortBy('account_id')->values()->all(),
            'income' => $reports->profitAndLoss(Carbon::parse('2026-12-01'), $through),
            'sheet' => $reports->balanceSheet($through),
            'cash_flow' => $reports->cashFlowStatement(Carbon::parse('2026-12-01'), $through),
        ], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }
}

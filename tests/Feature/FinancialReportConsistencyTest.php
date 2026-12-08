<?php

declare(strict_types=1);

use App\Filament\App\Pages\ConsolidatedReports;
use App\Models\Account;
use App\Models\ConsolidationGroup;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Services\ConsolidationService;
use App\Services\FinancialReportSnapshot;
use App\Services\FinancialStatementService;
use App\Services\NativeControlReconciliationService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->reportTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->reportOwner = $owner->fresh();
    $this->actingAs($this->reportOwner);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->reportTeam);
    $this->reportCash = Account::where('team_id', $this->reportTeam->getKey())->where('account_number', 1000)->sole();
    $this->reportRevenue = Account::where('team_id', $this->reportTeam->getKey())->where('account_number', 4000)->sole();
    $this->reportExpense = Account::where('team_id', $this->reportTeam->getKey())->where('account_number', 5100)->sole();
    $this->reportEquity = Account::where('team_id', $this->reportTeam->getKey())->where('account_number', 3000)->sole();
});

function postCashFlowJournal(Account $debit, Account $credit, string $amount, ?string $activity, string $date = '2026-06-01'): JournalEntry
{
    $entry = JournalEntry::factory()->create(['team_id' => $debit->team_id, 'user_id' => auth()->id(),
        'entry_date' => $date, 'entry_type' => 'general', 'cash_flow_activity' => $activity]);
    $entry->lines()->create(['account_id' => $debit->getKey(), 'debit_amount' => $amount, 'credit_amount' => '0.00']);
    $entry->lines()->create(['account_id' => $credit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => $amount]);
    $entry->post();

    return $entry;
}

it('derives gross operating investing and financing cash flows from classified posted journals', function (): void {
    $asset = Account::factory()->create(['team_id' => $this->reportTeam->getKey(), 'account_type' => 'fixed_asset',
        'normal_balance' => 'debit', 'opening_balance' => '0.00', 'balance' => '0.00']);
    postCashFlowJournal($this->reportCash, $this->reportEquity, '1000.00', 'financing');
    postCashFlowJournal($this->reportCash, $this->reportRevenue, '100.10', 'operating');
    postCashFlowJournal($this->reportExpense, $this->reportCash, '40.00', 'operating');
    postCashFlowJournal($asset, $this->reportCash, '300.00', 'investing');
    $draft = JournalEntry::factory()->create(['team_id' => $this->reportTeam->getKey(), 'entry_date' => '2026-06-01', 'cash_flow_activity' => 'operating']);
    $draft->lines()->create(['account_id' => $this->reportCash->getKey(), 'debit_amount' => '9999.00', 'credit_amount' => '0.00']);
    $draft->lines()->create(['account_id' => $this->reportRevenue->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '9999.00']);
    postCashFlowJournal($this->reportCash, $this->reportRevenue, '5.00', 'operating', '2026-07-01');
    $report = app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
    expect($report['method'])->toBe('direct')->and($report['operating_activities'])->toMatchArray([
        'cash_receipts' => '100.10', 'cash_payments' => '40.00', 'net_cash_from_operations' => '60.10'])
        ->and($report['investing_activities']['net_cash_from_investing'])->toBe('-300.00')
        ->and($report['financing_activities']['net_cash_from_financing'])->toBe('1000.00')
        ->and($report['beginning_cash'])->toBe('0.00')->and($report['ending_cash'])->toBe('760.10')
        ->and($report['net_change_in_cash'])->toBe('760.10')->and($report['reconciliation_variance'])->toBe('0.00')
        ->and($report['classification_complete'])->toBeTrue();
});

it('excludes noncash financing and cash transfers instead of inventing cash flows from profit', function (): void {
    $bank = Account::factory()->create(['team_id' => $this->reportTeam->getKey(), 'account_type' => 'bank',
        'normal_balance' => 'debit', 'opening_balance' => '0.00', 'balance' => '0.00']);
    postCashFlowJournal($bank, $this->reportCash, '0.01', 'operating');
    postCashFlowJournal($this->reportExpense, $this->reportEquity, '50.00', 'financing');
    $report = app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
    expect($report['net_change_in_cash'])->toBe('0.00')->and($report['operating_activities']['cash_receipts'])->toBe('0.00')
        ->and($report['financing_activities']['net_cash_from_financing'])->toBe('0.00')
        ->and($report['cash_transfers_excluded'])->toBe(1)->and($report['classification_complete'])->toBeTrue();
});

it('reports legacy unclassified cash explicitly and carries classification through a controlled reversal', function (): void {
    $entry = postCashFlowJournal($this->reportCash, $this->reportEquity, '12.34', null);
    $report = app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
    expect($report['unclassified_journals'][0])->toMatchArray(['journal_entry_id' => $entry->getKey(), 'reason' => 'activity_not_selected', 'net_cash' => '12.34'])
        ->and($report['unclassified_net_change_in_cash'])->toBe('12.34')->and($report['ending_cash'])->toBe('12.34')
        ->and($report['reconciled'])->toBeTrue()->and($report['classification_complete'])->toBeFalse();
    $classified = postCashFlowJournal($this->reportCash, $this->reportRevenue, '0.01', 'operating');
    $reversal = $classified->reverse('2026-06-02');
    expect($reversal->cash_flow_activity)->toBe('operating');
    $next = app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-02'), Carbon::parse('2026-06-02'));
    expect($next['operating_activities']['cash_payments'])->toBe('0.01')->and($next['net_change_in_cash'])->toBe('-0.01')
        ->and($next['classification_complete'])->toBeTrue();
});

it('marks mixed cash directions for review while reconciling their actual net cash', function (): void {
    $bank = Account::factory()->create(['team_id' => $this->reportTeam->getKey(), 'account_type' => 'bank',
        'normal_balance' => 'debit', 'opening_balance' => '0.00', 'balance' => '0.00']);
    $entry = JournalEntry::factory()->create(['team_id' => $this->reportTeam->getKey(), 'entry_date' => '2026-06-01', 'cash_flow_activity' => 'operating']);
    foreach ([[$this->reportCash, '10.00', '0.00'], [$bank, '0.00', '5.00'], [$this->reportRevenue, '0.00', '5.00']] as [$account, $debit, $credit]) {
        $entry->lines()->create(['account_id' => $account->getKey(), 'debit_amount' => $debit, 'credit_amount' => $credit]);
    }
    $entry->post();
    $report = app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
    expect($report['unclassified_journals'][0]['reason'])->toBe('mixed_cash_directions')
        ->and($report['net_change_in_cash'])->toBe('5.00')->and($report['reconciled'])->toBeTrue()
        ->and($report['classification_complete'])->toBeFalse();
});

it('keeps an entire report on its initially authorized team when the persisted selection changes during the read', function (): void {
    postCashFlowJournal($this->reportCash, $this->reportRevenue, '100.00', 'operating');
    postCashFlowJournal($this->reportExpense, $this->reportCash, '40.00', 'operating');
    $foreign = Team::forceCreate(['user_id' => User::factory()->create()->getKey(), 'name' => 'Foreign report', 'personal_team' => false]);
    $ownerId = $this->reportOwner->getKey();
    $switched = false;
    DB::listen(function (QueryExecuted $event) use (&$switched, $ownerId, $foreign): void {
        if (! $switched && str_contains($event->sql, 'from "accounts"') && in_array('revenue', $event->bindings, true)) {
            $switched = true;
            DB::table('users')->where('id', $ownerId)->update(['current_team_id' => $foreign->getKey()]);
        }
    });
    $report = app(FinancialStatementService::class)->profitAndLoss(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
    expect($switched)->toBeTrue()->and($report['revenue']['total'])->toBe('100.00')->and($report['expenses']['total'])->toBe('40.00')
        ->and($report['net_income'])->toBe('60.00');
    expect(app(FinancialStatementService::class)->profitAndLoss(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'))['net_income'])->toBe('0.00');
});

it('protects the financial interpretation of posted accounts through eventless persistence', function (string $field, string $method): void {
    postCashFlowJournal($this->reportCash, $this->reportRevenue, '20.00', 'operating');
    $account = $this->reportCash->fresh();
    $account->{$field} = match ($field) {
        'normal_balance' => 'credit', 'account_type' => 'expense', 'opening_balance' => '1.00', 'account_number' => 999001,
    };
    expect(fn () => $account->{$method}())->toThrow(DomainException::class, 'financial interpretation');
    expect($this->reportCash->fresh()->normal_balance)->toBe('debit')->and($this->reportCash->fresh()->opening_balance)->toBe('0.00');
})->with(['normal_balance', 'account_type', 'opening_balance', 'account_number'])->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('preserves legacy opening amounts as an explicit control variance and includes pre-2000 posted income', function (): void {
    $ar = Account::where('team_id', $this->reportTeam->getKey())->where('account_number', 1100)->sole();
    $ar->update(['opening_balance' => '0.01']);
    $control = app(NativeControlReconciliationService::class)->snapshot('2026-06-30');
    expect($control['receivables']['variance'])->toBe('0.01')->and($control['balances_agree'])->toBeFalse();
    postCashFlowJournal($this->reportCash, $this->reportRevenue, '10.00', 'operating', '1999-06-01');
    $balance = app(FinancialStatementService::class)->balanceSheet(Carbon::parse('1999-06-30'));
    expect($balance['equity']['retained_earnings'])->toBe('10.00');
});

it('rejects reversed periods and unavailable snapshot teams without poisoning the connection', function (): void {
    $level = DB::transactionLevel();
    expect(fn () => app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-30'), Carbon::parse('2026-06-01')))
        ->toThrow(ValidationException::class);
    expect(fn () => app(FinancialReportSnapshot::class)->read([9999999], fn (): array => []))->toThrow(DomainException::class);
    expect(DB::transactionLevel())->toBe($level);
    expect(postCashFlowJournal($this->reportCash, $this->reportRevenue, '0.01', 'operating')->is_posted)->toBeTrue();
});

it('propagates unclassified cash to group reporting and the actual report warning', function (): void {
    postCashFlowJournal($this->reportCash, $this->reportEquity, '12.34', null);
    $group = ConsolidationGroup::create(['name' => 'Review group', 'owner_team_id' => $this->reportTeam->getKey()]);
    $group->members()->attach($this->reportTeam);
    $report = app(ConsolidationService::class)->consolidatedCashFlow($group, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
    expect($report['consolidated']['unclassified_net_change_in_cash'])->toBe('12.34')->and($report['classification_complete'])->toBeFalse();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
    Livewire::test(ConsolidatedReports::class)->set('data', ['consolidation_group_id' => $group->getKey(), 'start_date' => '2026-06-01', 'end_date' => '2026-06-30'])
        ->call('generate')->assertSee('Review cash account setup')->assertSee('Unclassified cash flow')->assertSee('12.34');
});

it('exposes exact cash flow only through the persisted selected team and reporting ability', function (): void {
    postCashFlowJournal($this->reportCash, $this->reportRevenue, '0.01', 'operating');
    Sanctum::actingAs($this->reportOwner, ['general-ledger:read']);
    $this->getJson('/api/v1/general-ledger/cash-flow?start_date=2026-06-01&end_date=2026-06-30')->assertSuccessful()
        ->assertJsonPath('operating_activities.net_cash_from_operations', '0.01')->assertJsonPath('classification_complete', true);
    $this->getJson('/api/v1/general-ledger/cash-flow?start_date=2026-06-30&end_date=2026-06-01')->assertUnprocessable();
    $this->getJson('/api/v1/general-ledger/cash-flow?end_date=2026-02-30')->assertUnprocessable();
    $this->getJson('/api/v1/general-ledger/cash-flow?team_id=123')->assertUnprocessable();
    Sanctum::actingAs($this->reportOwner, ['invoices:read']);
    $this->getJson('/api/v1/general-ledger/cash-flow')->assertForbidden();
    Sanctum::actingAs($this->reportOwner, ['general-ledger:read']);
    DB::table('users')->where('id', $this->reportOwner->getKey())->update(['current_team_id' => null]);
    $this->getJson('/api/v1/general-ledger/cash-flow')->assertForbidden();
});

it('refuses to sum cash in different functional currencies', function (): void {
    $usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'is_default' => true]);
    $eur = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'EUR', 'is_default' => false]);
    $this->reportCash->update(['currency_id' => $usd->getKey()]);
    Account::factory()->create(['team_id' => $this->reportTeam->getKey(), 'account_type' => 'bank', 'normal_balance' => 'debit', 'currency_id' => $eur->getKey()]);
    expect(fn () => app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30')))
        ->toThrow(DomainException::class, 'one functional currency');
});

it('refuses to report a credit-normal cash chart without changing the ledger', function (): void {
    $this->reportCash->update(['normal_balance' => 'credit']);
    $other = postCashFlowJournal($this->reportExpense, $this->reportEquity, '21.53', null);
    $before = $other->fresh()->load('lines')->toArray();

    expect(fn () => app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30')))
        ->toThrow(DomainException::class, 'Cash-flow accounts require a debit-normal cash or bank account.')
        ->and($other->fresh()->load('lines')->toArray())->toBe($before);
});

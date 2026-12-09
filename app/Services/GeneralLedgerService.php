<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PersistedTeamAccess;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GeneralLedgerService
{
    public function __construct(protected ExchangeRateService $exchangeRateService) {}

    /**
     * The acting user's current team, or -1 when there is none — a sentinel that
     * matches no row (team ids are positive), so a tenantless call returns empty
     * rather than leaking every unassigned (team_id IS NULL) row.
     */
    private function scopedTeamId(): int
    {
        // GL is only reached in authenticated contexts (Sanctum API, Filament panel).
        return PersistedTeamAccess::selectedTeamId() ?? -1;
    }

    public function getAccountBalances($startDate, $endDate, ?Currency $displayCurrency = null)
    {
        return $this->postedReport(Carbon::parse($startDate), Carbon::parse($endDate), $displayCurrency, trial: false);
    }

    /**
     * The configured reporting currency (config accounting.reporting_currency,
     * by ISO code), or the default currency when unset.
     */
    public function reportingCurrency(): ?Currency
    {
        $code = config('accounting.reporting_currency');

        if ($code) {
            $currency = Currency::where('code', $code)->first();
            if ($currency) {
                return $currency;
            }
        }

        return Currency::where('is_default', true)->first();
    }

    public function getTrialBalance($date, ?Currency $displayCurrency = null)
    {
        return $this->postedReport(null, Carbon::parse($date), $displayCurrency, trial: true);
    }

    /**
     * @return Collection<int, covariant array{account_id: mixed, account_name: string, currency: string|null, balance?: string, debit?: string, credit?: string}>
     */
    private function postedReport(?Carbon $startDate, Carbon $endDate, ?Currency $displayCurrency, bool $trial): Collection
    {
        $teamId = $this->scopedTeamId();

        return app(FinancialReportSnapshot::class)->read([$teamId],
            fn (): Collection => $this->reportWithinSnapshot($teamId, $startDate, $endDate, $displayCurrency, $trial));
    }

    /** @return Collection<int, covariant array{account_id: mixed, account_name: string, currency: string|null, balance?: string, debit?: string, credit?: string}> */
    private function reportWithinSnapshot(int $teamId, ?Carbon $startDate, Carbon $endDate, ?Currency $displayCurrency, bool $trial): Collection
    {
        $defaultCurrency = Currency::query()->where('is_default', true)->first();
        $displayCurrency ??= $defaultCurrency;
        $accounts = Account::query()->where('team_id', $teamId)->with('currency')->get();
        $balances = app(FinancialStatementService::class)->withTeam($teamId)->postedBalances($accounts, $startDate, $endDate);
        $rates = [];

        return $accounts->map(function (Account $account) use ($balances, $defaultCurrency, $displayCurrency, $endDate, $trial, &$rates): array {
            $balance = $balances[$account->getKey()] ?? '0.00';
            $sourceCurrency = $account->currency ?? $defaultCurrency;
            if (bccomp($balance, '0.00', 2) !== 0 && $displayCurrency !== null && $sourceCurrency === null) {
                throw new \DomainException('An explicit source currency is required before reporting a converted balance.');
            }
            if (bccomp($balance, '0.00', 2) !== 0 && $displayCurrency !== null && $sourceCurrency !== null
                && $sourceCurrency->getKey() !== $displayCurrency->getKey()) {
                $pair = $sourceCurrency->getKey().':'.$displayCurrency->getKey();
                if (! array_key_exists($pair, $rates)) {
                    $rate = ExchangeRate::query()->where('from_currency_id', $sourceCurrency->getKey())
                        ->where('to_currency_id', $displayCurrency->getKey())->whereDate('date', '<=', $endDate->toDateString())
                        ->orderByDesc('date')->orderByDesc('exchange_rate_id')->first();
                    $value = $rate?->mergeCasts(['rate' => 'decimal:8'])->getAttribute('rate');
                    if (! is_numeric($value) || bccomp((string) $value, '0', 8) <= 0) {
                        throw new \DomainException('A persisted positive exchange rate on or before the report date is required.');
                    }
                    $rates[$pair] = (string) $value;
                }
                $balance = bcround(bcmul($balance, $rates[$pair], 10), 2);
            }
            $row = ['account_id' => $account->getKey(), 'account_name' => $account->account_name, 'currency' => $displayCurrency?->code];
            if (! $trial) {
                return $row + ['balance' => $balance];
            }
            $signedDebit = $account->normal_balance === 'debit' ? $balance : bcsub('0.00', $balance, 2);

            return $row + ['debit' => bccomp($signedDebit, '0.00', 2) > 0 ? $signedDebit : '0.00',
                'credit' => bccomp($signedDebit, '0.00', 2) < 0 ? bcsub('0.00', $signedDebit, 2) : '0.00'];
        });
    }

    public function getBudgetComparison($startDate, $endDate, ?Currency $displayCurrency = null)
    {
        if (! $displayCurrency instanceof Currency) {
            $displayCurrency = Currency::where('is_default', true)->first();
        }

        $budgetService = new BudgetService();

        return $budgetService->getBudgetComparison($startDate, $endDate);
    }

    public function getKeyMetrics(): array
    {
        return $this->keyMetricsForTeam($this->scopedTeamId());
    }

    /**
     * Read the dashboard for an explicit, authorized panel workspace without
     * replacing the persisted team used by other reporting and posting flows.
     *
     * @return array{state: 'empty'|'unknown'|'mixed'}|array{state: 'ready', currency: string, revenue: int, expenses: int, netIncome: int, revenueChart: list<float>, expensesChart: list<float>, netIncomeChart: list<float>}|null
     */
    public function getWorkspaceKeyMetrics(int $teamId): ?array
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            return null;
        }

        // Panel resource scopes can hide the actor itself for a non-default
        // workspace. Authorize this one workspace from its current ownership or
        // membership record, without altering scopes on the accounting queries.
        $member = DB::table('team_user')->select('team_id')->where('user_id', $actor->getKey());
        $canRead = DB::table('teams')->where('id', $teamId)
            ->where(fn ($query) => $query->where('user_id', $actor->getKey())->orWhereIn('id', $member))
            ->exists();

        if (! $canRead) {
            return null;
        }

        $today = now()->toImmutable()->startOfDay();
        $monthStart = $today->startOfMonth()->toDateString();
        $chartStart = $today->subDays(6);
        $start = min($monthStart, $chartStart->toDateString());
        // Read source currency and sums together. Never assign a default currency
        // to unlabelled amounts, convert silently, or aggregate distinct currencies.
        $rows = DB::table('transactions')
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->leftJoin('currencies', 'currencies.currency_id', '=', 'transactions.currency_id')
            ->where('transactions.team_id', $teamId)
            ->where('accounts.team_id', $teamId)
            ->where('transactions.status', 'posted')
            ->whereIn('accounts.account_type', ['revenue', 'expense'])
            ->where('transactions.transaction_date', '>=', $start)
            ->where('transactions.transaction_date', '<', $today->addDay()->toDateString())
            ->select('accounts.account_type', 'transactions.currency_id', 'currencies.code')
            ->selectRaw('DATE(transactions.transaction_date) AS activity_date, CAST(SUM(ROUND(transactions.amount * 100)) AS BIGINT) AS cents')
            ->groupByRaw('DATE(transactions.transaction_date)')
            ->groupBy('accounts.account_type', 'transactions.currency_id', 'currencies.code')
            ->get();

        if ($rows->isEmpty()) {
            return ['state' => 'empty'];
        }

        $currency = $rows->first()->code;
        if ($rows->contains(fn (object $row): bool => ! is_string($row->code) || trim($row->code) === '')) {
            return ['state' => 'unknown'];
        }
        if ($rows->pluck('currency_id')->unique()->count() !== 1) {
            return ['state' => 'mixed'];
        }
        assert(is_string($currency));

        $monthly = ['revenue' => 0, 'expense' => 0];
        $dates = array_map(fn (int $i): string => $chartStart->addDays($i)->toDateString(), range(0, 6));
        $daily = ['revenue' => array_fill_keys($dates, 0), 'expense' => array_fill_keys($dates, 0)];
        foreach ($rows as $row) {
            $date = (string) $row->activity_date;
            $type = (string) $row->account_type;
            $cents = (int) $row->cents;
            if ($date >= $monthStart) {
                $monthly[$type] += $cents;
            }
            if (isset($daily[$type][$date])) {
                $daily[$type][$date] += $cents;
            }
        }

        $revenue = array_values($daily['revenue']);
        $expense = array_values($daily['expense']);

        return [
            'state' => 'ready',
            'currency' => $currency,
            'revenue' => $monthly['revenue'],
            'expenses' => $monthly['expense'],
            'netIncome' => $monthly['revenue'] - $monthly['expense'],
            'revenueChart' => array_map(fn (int $cents): float => $cents / 100, $revenue),
            'expensesChart' => array_map(fn (int $cents): float => $cents / 100, $expense),
            'netIncomeChart' => array_map(fn (int $in, int $out): float => ($in - $out) / 100, $revenue, $expense),
        ];
    }

    private function keyMetricsForTeam(int $teamId): array
    {
        $startDate = now()->startOfMonth();
        $endDate = now();
        $previousStartDate = now()->subMonth()->startOfMonth();
        $previousEndDate = now()->subMonth()->endOfMonth();

        // Get current month revenue
        $revenue = Transaction::where('team_id', $teamId)
            ->where('status', 'posted')
            ->whereHas('account', function ($query) use ($teamId): void {
                $query->where('account_type', 'revenue')->where('team_id', $teamId);
            })
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->sum('amount');

        // Get previous month revenue for comparison
        $previousRevenue = Transaction::where('team_id', $teamId)
            ->where('status', 'posted')
            ->whereHas('account', function ($query) use ($teamId): void {
                $query->where('account_type', 'revenue')->where('team_id', $teamId);
            })
            ->whereBetween('transaction_date', [$previousStartDate, $previousEndDate])
            ->sum('amount');

        // Get current month expenses
        $expenses = Transaction::where('team_id', $teamId)
            ->where('status', 'posted')
            ->whereHas('account', function ($query) use ($teamId): void {
                $query->where('account_type', 'expense')->where('team_id', $teamId);
            })
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->sum('amount');

        // Get previous month expenses for comparison
        $previousExpenses = Transaction::where('team_id', $teamId)
            ->where('status', 'posted')
            ->whereHas('account', function ($query) use ($teamId): void {
                $query->where('account_type', 'expense')->where('team_id', $teamId);
            })
            ->whereBetween('transaction_date', [$previousStartDate, $previousEndDate])
            ->sum('amount');

        // Calculate net income
        $netIncome = $revenue - $expenses;
        $previousNetIncome = $previousRevenue - $previousExpenses;

        // Generate chart data (last 7 days)
        $revenueChart = $this->generateChartData($teamId, 'revenue', 7);
        $expensesChart = $this->generateChartData($teamId, 'expense', 7);
        $netIncomeChart = array_map(fn (int $i): int|float => $revenueChart[$i] - $expensesChart[$i], range(0, 6));

        return [
            'revenue' => $revenue,
            'previousRevenue' => $previousRevenue,
            'revenueChange' => $previousRevenue > 0 ? (($revenue - $previousRevenue) / $previousRevenue) * 100 : 0,
            'expenses' => $expenses,
            'previousExpenses' => $previousExpenses,
            'expensesChange' => $previousExpenses > 0 ? (($expenses - $previousExpenses) / $previousExpenses) * 100 : 0,
            'netIncome' => $netIncome,
            'previousNetIncome' => $previousNetIncome,
            'netIncomeChange' => $previousNetIncome > 0 ? (($netIncome - $previousNetIncome) / $previousNetIncome) * 100 : 0,
            'revenueChart' => $revenueChart,
            'expensesChart' => $expensesChart,
            'netIncomeChart' => $netIncomeChart,
        ];
    }

    /**
     * @return mixed[]
     */
    private function generateChartData(int $teamId, string $accountType, int $days): array
    {
        $data = [];
        $startDate = now()->subDays($days - 1);

        for ($i = 0; $i < $days; $i++) {
            $currentDate = (clone $startDate)->addDays($i);

            $amount = Transaction::where('team_id', $teamId)
                ->where('status', 'posted')
                ->whereHas('account', function ($query) use ($accountType, $teamId): void {
                    $query->where('account_type', $accountType)->where('team_id', $teamId);
                })
                ->whereDate('transaction_date', $currentDate)
                ->sum('amount');

            $data[] = $amount;
        }

        return $data;
    }
}

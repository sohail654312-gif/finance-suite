<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntryLine;
use App\Support\PersistedTeamAccess;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class FinancialStatementService
{
    /**
     * When set, statements are produced for this team instead of the acting
     * user's current team. Lets consolidation compute any member team without
     * an auth context (see withTeam()).
     */
    private ?int $teamOverride = null;

    /**
     * An immutable copy scoped to a specific team. Every statement method
     * resolves its team through scopedTeamId(), so this reparameterizes all of
     * them without threading a team id through each call.
     */
    public function withTeam(int $teamId): self
    {
        $clone = clone $this;
        $clone->teamOverride = $teamId;

        return $clone;
    }

    /**
     * The team to scope to: an explicit override, else the acting user's
     * current team, else -1 — a sentinel that matches no row (team ids are
     * positive), so a tenantless call returns empty rather than leaking every
     * unassigned (team_id IS NULL) row.
     *
     * Mirrors GeneralLedgerService::scopedTeamId(); statements are only produced
     * in authenticated contexts (Sanctum API, Filament panel) or via withTeam().
     */
    private function scopedTeamId(): int
    {
        return $this->teamOverride ?? PersistedTeamAccess::selectedTeamId() ?? -1;
    }

    /**
     * Generate Profit & Loss (Income Statement) for a given period
     */
    public function profitAndLoss(Carbon $startDate, Carbon $endDate): array
    {
        $teamId = $this->scopedTeamId();

        // Get revenue accounts (income)
        $revenueAccounts = Account::where('team_id', $teamId)
            ->where('account_type', 'revenue')
            ->orderBy('account_number')
            ->get();

        // Get expense accounts
        $expenseAccounts = Account::where('team_id', $teamId)
            ->where('account_type', 'expense')
            ->whereRaw('LOWER(account_name) NOT LIKE ?', ['%cost of goods%'])
            ->orderBy('account_number')
            ->get();

        // Get cost of goods sold accounts (nested OR keeps the team_id filter from
        // being short-circuited by the name match — AND binds tighter than OR).
        $cogsAccounts = Account::where('team_id', $teamId)
            ->where(function ($query): void {
                $query->where('account_type', 'cost_of_goods_sold')
                    ->orWhereRaw('LOWER(account_name) LIKE ?', ['%cost of goods%']);
            })
            ->orderBy('account_number')
            ->get();

        // Calculate balances for each account
        $revenue = $this->calculateAccountsBalance($revenueAccounts, $startDate, $endDate);
        $cogs = $this->calculateAccountsBalance($cogsAccounts, $startDate, $endDate);
        $expenses = $this->calculateAccountsBalance($expenseAccounts, $startDate, $endDate);

        // Calculate totals
        $totalRevenue = $this->sumBalances($revenue);
        $totalCogs = $this->sumBalances($cogs);
        $grossProfit = bcsub($totalRevenue, $totalCogs, 2);
        $totalExpenses = $this->sumBalances($expenses);
        $netIncome = bcsub($grossProfit, $totalExpenses, 2);

        return [
            'period' => [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
            ],
            'revenue' => [
                'accounts' => $revenue,
                'total' => $totalRevenue,
            ],
            'cost_of_goods_sold' => [
                'accounts' => $cogs,
                'total' => $totalCogs,
            ],
            'gross_profit' => $grossProfit,
            'expenses' => [
                'accounts' => $expenses,
                'total' => $totalExpenses,
            ],
            'net_income' => $netIncome,
        ];
    }

    /**
     * Generate Balance Sheet for a given date
     */
    public function balanceSheet(Carbon $asOfDate): array
    {
        $teamId = $this->scopedTeamId();

        // Get asset accounts
        $assetAccounts = Account::where('team_id', $teamId)
            ->whereIn('account_type', ['asset', 'bank', 'current_asset', 'fixed_asset', 'other_asset'])
            ->orderBy('account_number')
            ->get();

        // Get liability accounts
        $liabilityAccounts = Account::where('team_id', $teamId)
            ->whereIn('account_type', ['liability', 'current_liability', 'long_term_liability'])
            ->orderBy('account_number')
            ->get();

        // Get equity accounts
        $equityAccounts = Account::where('team_id', $teamId)
            ->where('account_type', 'equity')
            ->orderBy('account_number')
            ->get();

        // Calculate balances as of date
        $assets = $this->calculateAccountsBalance($assetAccounts, null, $asOfDate);
        $liabilities = $this->calculateAccountsBalance($liabilityAccounts, null, $asOfDate);
        $equity = $this->calculateAccountsBalance($equityAccounts, null, $asOfDate);

        // Calculate retained earnings (net income for the period)
        $retainedEarnings = $this->calculateRetainedEarnings($asOfDate);

        // Calculate totals
        $totalAssets = $this->sumBalances($assets);
        $totalLiabilities = $this->sumBalances($liabilities);
        $totalEquity = bcadd($this->sumBalances($equity), $retainedEarnings, 2);

        return [
            'as_of_date' => $asOfDate->toDateString(),
            'assets' => [
                'accounts' => $assets,
                'total' => $totalAssets,
            ],
            'liabilities' => [
                'accounts' => $liabilities,
                'total' => $totalLiabilities,
            ],
            'equity' => [
                'accounts' => $equity,
                'retained_earnings' => $retainedEarnings,
                'total' => $totalEquity,
            ],
            'total_liabilities_and_equity' => bcadd($totalLiabilities, $totalEquity, 2),
        ];
    }

    /**
     * Generate Cash Flow Statement for a given period
     */
    public function cashFlowStatement(Carbon $startDate, Carbon $endDate): array
    {
        // Get net income from P&L
        $profitLoss = $this->profitAndLoss($startDate, $endDate);
        $netIncome = $profitLoss['net_income'];

        // Operating Activities
        $operatingActivities = $this->calculateOperatingCashFlow($startDate, $endDate, (float) $netIncome);

        // Investing Activities
        $investingActivities = $this->calculateInvestingCashFlow($startDate, $endDate);

        // Financing Activities
        $financingActivities = $this->calculateFinancingCashFlow($startDate, $endDate);

        // Calculate net change in cash
        $netCashFlow = $operatingActivities['net_cash_from_operations']
                      + $investingActivities['net_cash_from_investing']
                      + $financingActivities['net_cash_from_financing'];

        // Get beginning and ending cash balances
        $beginningCash = $this->getCashBalance($startDate->copy()->subDay());
        $endingCash = $this->getCashBalance($endDate);

        return [
            'period' => [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
            ],
            'operating_activities' => $operatingActivities,
            'investing_activities' => $investingActivities,
            'financing_activities' => $financingActivities,
            'net_change_in_cash' => $netCashFlow,
            'beginning_cash' => $beginningCash,
            'ending_cash' => $endingCash,
        ];
    }

    /**
     * Calculate account balances for given accounts and date range
     *
     * @param  Collection  $accounts
     * @param  Carbon|null  $startDate
     * @param  Carbon  $endDate
     * @return Collection
     */
    protected function calculateAccountsBalance($accounts, $startDate, $endDate)
    {
        $balances = $this->postedBalances($accounts, $startDate, $endDate);

        return $accounts->map(function ($account) use ($balances): array {
            $balance = $balances[$account->id] ?? '0.00';

            return [
                'id' => $account->id,
                'code' => $account->account_number,
                'name' => $account->account_name,
                'type' => $account->account_type,
                'balance' => $balance,
            ];
        })->filter(
            // Only show accounts with non-zero balances
            fn ($account): bool => bccomp($account['balance'], '0.00', 2) !== 0);
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<int, string>
     */
    public function postedBalances(Collection $accounts, ?Carbon $startDate, Carbon $endDate): array
    {
        $teamId = $this->scopedTeamId();
        $sources = Account::query()->where('team_id', $teamId)->whereKey($accounts->pluck('id')->all())->get()->keyBy('id');
        $balances = [];
        foreach ($sources as $account) {
            $balances[$account->id] = $startDate === null ? bcadd((string) ($account->getRawOriginal('opening_balance') ?? '0.00'), '0.00', 2) : '0.00';
        }
        $lines = JournalEntryLine::query()->whereIn('account_id', $sources->modelKeys())
            ->whereHas('journalEntry', function ($query) use ($teamId, $startDate, $endDate): void {
                $query->where('team_id', $teamId)->where('is_posted', true)->whereDate('entry_date', '<=', $endDate->toDateString());
                if ($startDate !== null) {
                    $query->whereDate('entry_date', '>=', $startDate->toDateString());
                }
            })->cursor();
        foreach ($lines as $line) {
            $account = $sources->get($line->account_id);
            if ($account === null) {
                throw new \DomainException('A posted report line requires its scoped account.');
            }
            $movement = bcsub(ApprovalCandidateSnapshot::decimal($line->getRawOriginal('debit_amount')),
                ApprovalCandidateSnapshot::decimal($line->getRawOriginal('credit_amount')), 2);
            $balances[$line->account_id] = $account->normal_balance === 'debit'
                ? bcadd($balances[$line->account_id], $movement, 2) : bcsub($balances[$line->account_id], $movement, 2);
        }

        return $balances;
    }

    /** @param Collection<int, array<string, mixed>> $accounts */
    private function sumBalances(Collection $accounts): string
    {
        $total = '0.00';
        foreach ($accounts as $account) {
            $total = bcadd($total, $account['balance'], 2);
        }

        return $total;
    }

    /**
     * Get account balance for a specific period
     *
     * @param  Carbon|null  $startDate
     */
    protected function getAccountBalance(int $accountId, $startDate, Carbon $endDate): float
    {
        $accounts = Account::query()->where('team_id', $this->scopedTeamId())->whereKey($accountId)->get();

        return (float) ($this->postedBalances($accounts, $startDate, $endDate)[$accountId] ?? '0.00');
    }

    /**
     * Calculate retained earnings as of a specific date
     */
    protected function calculateRetainedEarnings(Carbon $asOfDate): string
    {
        // Get net income from the beginning of time to the as-of date
        $startOfTime = Carbon::parse('2000-01-01'); // Or your company's start date
        $profitLoss = $this->profitAndLoss($startOfTime, $asOfDate);

        return $profitLoss['net_income'];
    }

    /**
     * Calculate operating cash flow
     */
    protected function calculateOperatingCashFlow(Carbon $startDate, Carbon $endDate, float $netIncome): array
    {
        // Simplified version - in a real implementation, you'd add back non-cash expenses
        // and adjust for changes in working capital

        $adjustments = [
            'depreciation' => 0, // Would need to calculate from depreciation entries
            'accounts_receivable_change' => 0,
            'accounts_payable_change' => 0,
            'inventory_change' => 0,
        ];

        $netCashFromOperations = $netIncome + array_sum($adjustments);

        return [
            'net_income' => $netIncome,
            'adjustments' => $adjustments,
            'net_cash_from_operations' => $netCashFromOperations,
        ];
    }

    /**
     * Calculate investing cash flow
     */
    protected function calculateInvestingCashFlow(Carbon $startDate, Carbon $endDate): array
    {
        // Get cash flows from investing activities (purchase/sale of fixed assets, investments)
        $fixedAssetPurchases = 0; // Would calculate from asset acquisition transactions
        $fixedAssetSales = 0;

        return [
            'fixed_asset_purchases' => $fixedAssetPurchases,
            'fixed_asset_sales' => $fixedAssetSales,
            'net_cash_from_investing' => $fixedAssetSales - $fixedAssetPurchases,
        ];
    }

    /**
     * Calculate financing cash flow
     */
    protected function calculateFinancingCashFlow(Carbon $startDate, Carbon $endDate): array
    {
        // Get cash flows from financing activities (loans, equity, dividends)
        $loanProceeds = 0; // Would calculate from loan transactions
        $loanRepayments = 0;
        $ownerContributions = 0;
        $ownerDraws = 0;

        return [
            'loan_proceeds' => $loanProceeds,
            'loan_repayments' => $loanRepayments,
            'owner_contributions' => $ownerContributions,
            'owner_draws' => $ownerDraws,
            'net_cash_from_financing' => $loanProceeds - $loanRepayments + $ownerContributions - $ownerDraws,
        ];
    }

    /**
     * Get cash balance as of a specific date
     */
    protected function getCashBalance(Carbon $asOfDate): float
    {
        $cashAccounts = Account::where('team_id', $this->scopedTeamId())
            ->where(function ($query): void {
                $query->whereIn('account_type', ['bank', 'cash'])
                    ->orWhere('account_name', 'like', '%cash%');
            })
            ->get();

        return $cashAccounts->sum(fn ($account): float => $this->getAccountBalance($account->id, null, $asOfDate));
    }
}

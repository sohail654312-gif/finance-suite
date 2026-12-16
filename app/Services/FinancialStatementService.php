<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\PersistedTeamAccess;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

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
     * @template TResult of array
     *
     * @param  Closure(self): TResult  $report
     * @return TResult
     */
    private function readReport(Closure $report): array
    {
        $teamId = $this->scopedTeamId();

        return app(FinancialReportSnapshot::class)->read([$teamId], fn () => $report($this->withTeam($teamId)));
    }

    private function validatePeriod(?Carbon $start, Carbon $end): void
    {
        if ($start !== null) {
            Validator::make(['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
                ['end_date' => 'after_or_equal:start_date'])->validate();
        }
    }

    /**
     * Generate Profit & Loss (Income Statement) for a given period
     */
    public function profitAndLoss(Carbon $startDate, Carbon $endDate): array
    {
        $this->validatePeriod($startDate, $endDate);

        return $this->readReport(fn (self $snapshot): array => $snapshot->profitAndLossWithinSnapshot($startDate, $endDate));
    }

    private function profitAndLossWithinSnapshot(Carbon $startDate, Carbon $endDate): array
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
        $revenue = $this->calculateAccountsBalance($revenueAccounts, $startDate, $endDate, 'credit');
        $cogs = $this->calculateAccountsBalance($cogsAccounts, $startDate, $endDate, 'debit');
        $expenses = $this->calculateAccountsBalance($expenseAccounts, $startDate, $endDate, 'debit');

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
        return $this->readReport(fn (self $snapshot): array => $snapshot->balanceSheetWithinSnapshot($asOfDate));
    }

    private function balanceSheetWithinSnapshot(Carbon $asOfDate): array
    {
        $teamId = $this->scopedTeamId();

        // Get asset accounts
        $assetAccounts = Account::where('team_id', $teamId)
            ->whereIn('account_type', ['asset', 'bank', 'cash', 'current_asset', 'fixed_asset', 'other_asset'])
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

        // Express each balance in the section's normal direction, not the account's own direction
        $assets = $this->calculateAccountsBalance($assetAccounts, null, $asOfDate, 'debit');
        $liabilities = $this->calculateAccountsBalance($liabilityAccounts, null, $asOfDate, 'credit');
        $equity = $this->calculateAccountsBalance($equityAccounts, null, $asOfDate, 'credit');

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
        $this->validatePeriod($startDate, $endDate);

        return $this->readReport(fn (self $snapshot): array => $snapshot->cashFlowWithinSnapshot($startDate, $endDate));
    }

    /**
     * Calculate account balances for given accounts and date range
     *
     * @param  Collection  $accounts
     * @param  Carbon|null  $startDate
     * @param  Carbon  $endDate
     * @return Collection
     */
    protected function calculateAccountsBalance($accounts, $startDate, $endDate, string $presentationSide)
    {
        $balances = $this->postedBalances($accounts, $startDate, $endDate);

        return $accounts->map(function ($account) use ($balances, $presentationSide): array {
            $balance = $balances[$account->id] ?? '0.00';
            if ($presentationSide !== $account->normal_balance) {
                $balance = bcsub('0.00', $balance, 2);
            }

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
        $this->validatePeriod($startDate, $endDate);

        return $this->readReport(fn (self $snapshot): array => $snapshot->balancesWithinSnapshot($accounts, $startDate, $endDate));
    }

    /** @param Collection<int, Account> $accounts
     * @return array<int, string>
     */
    private function balancesWithinSnapshot(Collection $accounts, ?Carbon $startDate, Carbon $endDate): array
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
            $account = $sources[$line->account_id];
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

    protected function calculateRetainedEarnings(Carbon $asOfDate): string
    {
        $first = JournalEntry::query()->where('team_id', $this->scopedTeamId())->where('is_posted', true)
            ->whereDate('entry_date', '<=', $asOfDate->toDateString())->min('entry_date');

        return $first === null ? '0.00' : $this->profitAndLossWithinSnapshot(Carbon::parse($first), $asOfDate)['net_income'];
    }

    /**
     * Read the opening and closing cash controls in one ledger pass, independently
     * of the journal classifications below. Cash accounts have already been
     * validated as debit-normal and share the locked report snapshot.
     *
     * @param  Collection<int, Account>  $cash
     * @return array{string, string}
     */
    private function cashBalancesWithinWindow(Collection $cash, int $teamId, Carbon $startDate, Carbon $endDate): array
    {
        $beginning = '0.00';
        foreach ($cash as $account) {
            $beginning = bcadd($beginning, (string) ($account->getRawOriginal('opening_balance') ?? '0.00'), 2);
        }
        $ending = $beginning;
        $firstDay = $startDate->toDateString();
        $lines = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entry_lines.account_id', $cash->pluck('id')->all())
            ->where('journal_entries.team_id', $teamId)->where('journal_entries.is_posted', true)
            ->whereDate('journal_entries.entry_date', '<=', $endDate->toDateString())
            ->select(['journal_entry_lines.debit_amount', 'journal_entry_lines.credit_amount',
                'journal_entries.entry_date as report_entry_date'])
            ->toBase()->cursor();

        foreach ($lines as $line) {
            $movement = bcsub(ApprovalCandidateSnapshot::decimal($line->debit_amount),
                ApprovalCandidateSnapshot::decimal($line->credit_amount), 2);
            $ending = bcadd($ending, $movement, 2);
            if (substr((string) $line->report_entry_date, 0, 10) < $firstDay) {
                $beginning = bcadd($beginning, $movement, 2);
            }
        }

        return [$beginning, $ending];
    }

    /** @return array<string, mixed> */
    private function cashFlowWithinSnapshot(Carbon $startDate, Carbon $endDate): array
    {
        $teamId = $this->scopedTeamId();
        $cash = Account::query()->where('team_id', $teamId)->where(function ($query): void {
            $query->where('account_number', 1000)->orWhereIn('account_type', ['bank', 'cash']);
        })->with('currency')->get();
        foreach ($cash as $account) {
            if (! in_array($account->account_type, ['asset', 'bank', 'cash'], true) || $account->normal_balance !== 'debit') {
                throw new \DomainException('Cash-flow accounts require a debit-normal cash or bank account.');
            }
        }
        $defaultCurrency = Currency::query()->where('is_default', true)->first();
        if ($cash->map(fn (Account $account): string => (string) ($account->currency_id ?? $defaultCurrency?->getKey() ?? 'base'))->unique()->count() > 1) {
            throw new \DomainException('Cash-flow accounts require one functional currency; convert foreign cash before combining it.');
        }
        [$beginning, $ending] = $this->cashBalancesWithinWindow($cash, $teamId, $startDate, $endDate);
        $activities = array_fill_keys(['operating', 'investing', 'financing'], ['cash_receipts' => '0.00', 'cash_payments' => '0.00']);
        $cashIds = array_fill_keys($cash->modelKeys(), true);
        $unclassified = [];
        $movement = '0.00';
        $unclassifiedNet = '0.00';
        $transfers = 0;
        $journals = JournalEntry::query()->where('team_id', $teamId)->where('is_posted', true)
            ->whereDate('entry_date', '>=', $startDate->toDateString())->whereDate('entry_date', '<=', $endDate->toDateString())
            ->whereHas('lines', fn ($query) => $query->whereIn('account_id', array_keys($cashIds)))
            ->select(['id', 'entry_date', 'reference_number', 'cash_flow_activity'])
            ->with(['lines' => static function (Relation $lines): void {
                // Ownership is the only counter-account fact this report needs.
                $lines->leftJoin('accounts as report_accounts', 'report_accounts.id', '=', 'journal_entry_lines.account_id')
                    ->select(['journal_entry_lines.journal_entry_id', 'journal_entry_lines.account_id',
                        'journal_entry_lines.debit_amount', 'journal_entry_lines.credit_amount',
                        'report_accounts.team_id as report_account_team_id']);
            }])
            ->lazyById(512);
        foreach ($journals as $journal) {
            $cashIn = '0.00';
            $cashOut = '0.00';
            $debits = '0.00';
            $credits = '0.00';
            $allCash = true;
            $valid = $journal->lines->count() >= 2;
            foreach ($journal->lines as $line) {
                $debit = ApprovalCandidateSnapshot::decimal($line->getRawOriginal('debit_amount'));
                $credit = ApprovalCandidateSnapshot::decimal($line->getRawOriginal('credit_amount'));
                $debits = bcadd($debits, $debit, 2);
                $credits = bcadd($credits, $credit, 2);
                $valid = $valid && (int) $line->getRawOriginal('report_account_team_id') === $teamId
                    && ((bccomp($debit, '0.00', 2) > 0) !== (bccomp($credit, '0.00', 2) > 0));
                if (isset($cashIds[$line->account_id])) {
                    $cashIn = bcadd($cashIn, $debit, 2);
                    $cashOut = bcadd($cashOut, $credit, 2);
                } else {
                    $allCash = false;
                }
            }
            $valid = $valid && bccomp($debits, $credits, 2) === 0;
            $net = bcsub($cashIn, $cashOut, 2);
            $movement = bcadd($movement, $net, 2);
            if ($valid && $allCash && bccomp($net, '0.00', 2) === 0) {
                $transfers++;

                continue;
            }
            $reason = match (true) {
                ! $valid => 'invalid_posted_journal',
                bccomp($cashIn, '0.00', 2) > 0 && bccomp($cashOut, '0.00', 2) > 0 => 'mixed_cash_directions',
                ! array_key_exists((string) $journal->cash_flow_activity, $activities) => 'activity_not_selected',
                default => null,
            };
            if ($reason !== null) {
                $unclassified[] = ['journal_entry_id' => $journal->getKey(), 'entry_date' => $journal->entry_date->toDateString(),
                    'reference_number' => $journal->reference_number, 'cash_receipts' => $cashIn, 'cash_payments' => $cashOut,
                    'net_cash' => $net, 'reason' => $reason];
                $unclassifiedNet = bcadd($unclassifiedNet, $net, 2);

                continue;
            }
            $activity = (string) $journal->cash_flow_activity;
            $activities[$activity]['cash_receipts'] = bcadd($activities[$activity]['cash_receipts'], $cashIn, 2);
            $activities[$activity]['cash_payments'] = bcadd($activities[$activity]['cash_payments'], $cashOut, 2);
        }
        $keys = ['operating' => 'net_cash_from_operations', 'investing' => 'net_cash_from_investing', 'financing' => 'net_cash_from_financing'];
        $classified = '0.00';
        foreach ($keys as $activity => $key) {
            $activities[$activity][$key] = bcsub($activities[$activity]['cash_receipts'], $activities[$activity]['cash_payments'], 2);
            $classified = bcadd($classified, $activities[$activity][$key], 2);
        }
        $variance = bcsub(bcsub($ending, $beginning, 2), $movement, 2);
        $firstCash = $cash->first();
        $currency = $firstCash !== null ? ($firstCash->currency ?? $defaultCurrency) : $defaultCurrency;

        return ['method' => 'direct', 'period' => ['start_date' => $startDate->toDateString(), 'end_date' => $endDate->toDateString()],
            'team_id' => $teamId, 'currency' => $currency?->code,
            'operating_activities' => $activities['operating'], 'investing_activities' => $activities['investing'],
            'financing_activities' => $activities['financing'], 'beginning_cash' => $beginning, 'ending_cash' => $ending,
            'net_change_in_cash' => $movement, 'classified_change_in_cash' => $classified, 'unclassified_net_change_in_cash' => $unclassifiedNet,
            'unclassified_journals' => $unclassified, 'cash_transfers_excluded' => $transfers,
            'cash_accounts_configured' => $cash->isNotEmpty(), 'reconciliation_variance' => $variance,
            'reconciled' => bccomp($variance, '0.00', 2) === 0,
            'classification_complete' => $cash->isNotEmpty() && $unclassified === [] && bccomp($variance, '0.00', 2) === 0];
    }
}

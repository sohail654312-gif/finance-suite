<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ConsolidationGroup;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Carbon\Carbon;

/**
 * Group-level financial statements: aggregate each member team's statement,
 * then net out intercompany amounts (P&L + balance sheet) so a group doesn't
 * double-count sales/loans between its own members.
 *
 * Cash flow consolidates by simple sum this increment (no cash-flow-specific
 * eliminations — see the design spec).
 *
 * CONSTRAINT (until the deferred intercompany-entry authoring UI lands): an
 * intercompany entry is assumed to carry a single in-scope receivable/payable
 * line per side (A/R on the seller, A/P on the buyer). Elimination sums every
 * tagged line of the eliminable types, so a cash-SETTLED or multi-line
 * intercompany entry would over-eliminate. Cash/bank is therefore deliberately
 * excluded from eliminable assets below — an intercompany balance is a
 * receivable/payable, never cash — which defuses the settlement footgun.
 */
class ConsolidationService
{
    /**
     * Asset types eligible for intercompany elimination — the balance-sheet
     * asset types minus cash/bank. Intercompany balances are receivables, not
     * cash, so a cash settlement line on a tagged entry must not be swept into
     * eliminations. (Combined asset totals come from FinancialStatementService,
     * which keeps its own full asset-type list.)
     */
    private const ELIMINABLE_ASSET_TYPES = ['asset', 'current_asset', 'fixed_asset', 'other_asset'];

    /** Balance-sheet liability account types. */
    private const LIABILITY_TYPES = ['liability', 'current_liability', 'long_term_liability'];

    /** Account types whose normal balance is a debit (mirror getAccountBalance). */
    private const DEBIT_NORMAL = ['asset', 'expense', 'bank', 'current_asset', 'fixed_asset', 'other_asset', 'cost_of_goods_sold'];

    /**
     * @return array<string, mixed>
     */
    public function consolidatedProfitAndLoss(ConsolidationGroup $group, Carbon $start, Carbon $end): array
    {
        $memberIds = $this->memberIds($group);

        return app(FinancialReportSnapshot::class)->read($memberIds,
            fn (): array => $this->profitAndLossWithinSnapshot($memberIds, $start, $end));
    }

    /** @param list<int> $memberIds */
    private function profitAndLossWithinSnapshot(array $memberIds, Carbon $start, Carbon $end): array
    {
        $members = [];
        $combined = ['revenue' => 0.0, 'cost_of_goods_sold' => 0.0, 'gross_profit' => 0.0, 'expenses' => 0.0, 'net_income' => 0.0];

        foreach ($memberIds as $id) {
            $pl = $this->statements()->withTeam($id)->profitAndLoss($start, $end);
            $members[] = ['team_id' => $id, 'statement' => $pl];
            $combined['revenue'] += (float) $pl['revenue']['total'];
            $combined['cost_of_goods_sold'] += (float) $pl['cost_of_goods_sold']['total'];
            $combined['expenses'] += (float) $pl['expenses']['total'];
            $combined['gross_profit'] += (float) $pl['gross_profit'];
            $combined['net_income'] += (float) $pl['net_income'];
        }

        $eliminations = [
            'revenue' => $this->intercompanyBalance($memberIds, ['revenue'], $start, $end),
            'cost_of_goods_sold' => $this->intercompanyBalance($memberIds, ['cost_of_goods_sold'], $start, $end),
            'expenses' => $this->intercompanyBalance($memberIds, ['expense'], $start, $end),
        ];

        $revenue = $combined['revenue'] - $eliminations['revenue'];
        $cogs = $combined['cost_of_goods_sold'] - $eliminations['cost_of_goods_sold'];
        $expenses = $combined['expenses'] - $eliminations['expenses'];
        $grossProfit = $revenue - $cogs;

        return [
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'members' => $members,
            'combined' => $combined,
            'eliminations' => $eliminations,
            'consolidated' => [
                'revenue' => $revenue,
                'cost_of_goods_sold' => $cogs,
                'gross_profit' => $grossProfit,
                'expenses' => $expenses,
                'net_income' => $grossProfit - $expenses,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function consolidatedBalanceSheet(ConsolidationGroup $group, Carbon $asOf): array
    {
        $memberIds = $this->memberIds($group);

        return app(FinancialReportSnapshot::class)->read($memberIds,
            fn (): array => $this->balanceSheetWithinSnapshot($memberIds, $asOf));
    }

    /** @param list<int> $memberIds */
    private function balanceSheetWithinSnapshot(array $memberIds, Carbon $asOf): array
    {
        $members = [];
        $combined = ['assets' => 0.0, 'liabilities' => 0.0, 'equity' => 0.0];

        foreach ($memberIds as $id) {
            $bs = $this->statements()->withTeam($id)->balanceSheet($asOf);
            $members[] = ['team_id' => $id, 'statement' => $bs];
            $combined['assets'] += (float) $bs['assets']['total'];
            $combined['liabilities'] += (float) $bs['liabilities']['total'];
            $combined['equity'] += (float) $bs['equity']['total'];
        }

        $eliminations = [
            'assets' => $this->intercompanyBalance($memberIds, self::ELIMINABLE_ASSET_TYPES, null, $asOf),
            'liabilities' => $this->intercompanyBalance($memberIds, self::LIABILITY_TYPES, null, $asOf),
        ];

        $assets = $combined['assets'] - $eliminations['assets'];
        $liabilities = $combined['liabilities'] - $eliminations['liabilities'];
        $equity = $combined['equity'];

        return [
            'as_of_date' => $asOf->toDateString(),
            'members' => $members,
            'combined' => $combined,
            'eliminations' => $eliminations,
            'consolidated' => [
                'assets' => $assets,
                'liabilities' => $liabilities,
                'equity' => $equity,
                'total_liabilities_and_equity' => $liabilities + $equity,
            ],
        ];
    }

    /**
     * Cash flow: simple sum across members, no eliminations this increment.
     *
     * @return array<string, mixed>
     */
    public function consolidatedCashFlow(ConsolidationGroup $group, Carbon $start, Carbon $end): array
    {
        $memberIds = $this->memberIds($group);

        return app(FinancialReportSnapshot::class)->read($memberIds,
            fn (): array => $this->cashFlowWithinSnapshot($memberIds, $start, $end));
    }

    /** @param list<int> $memberIds */
    private function cashFlowWithinSnapshot(array $memberIds, Carbon $start, Carbon $end): array
    {
        $members = [];
        $combined = array_fill_keys(['operating', 'investing', 'financing', 'net_change_in_cash', 'beginning_cash', 'ending_cash', 'unclassified_net_change_in_cash'], '0.00');
        $complete = $memberIds !== [];
        $reconciled = true;
        $currencies = [];

        foreach ($memberIds as $id) {
            $cf = $this->statements()->withTeam($id)->cashFlowStatement($start, $end);
            $members[] = ['team_id' => $id, 'statement' => $cf];
            $combined['operating'] = bcadd($combined['operating'], $cf['operating_activities']['net_cash_from_operations'], 2);
            $combined['investing'] = bcadd($combined['investing'], $cf['investing_activities']['net_cash_from_investing'], 2);
            $combined['financing'] = bcadd($combined['financing'], $cf['financing_activities']['net_cash_from_financing'], 2);
            foreach (['net_change_in_cash', 'beginning_cash', 'ending_cash', 'unclassified_net_change_in_cash'] as $field) {
                $combined[$field] = bcadd($combined[$field], $cf[$field], 2);
            }
            $complete = $complete && $cf['classification_complete'];
            $reconciled = $reconciled && $cf['reconciled'];
            $currencies[] = $cf['currency'];
        }
        if (count(array_unique($currencies)) > 1) {
            throw new \DomainException('Group cash flows require a common reporting currency.');
        }
        $intercompanyCash = JournalEntry::query()->whereIn('team_id', $memberIds)->whereIn('counterparty_team_id', $memberIds)
            ->where('is_posted', true)->whereDate('entry_date', '>=', $start->toDateString())->whereDate('entry_date', '<=', $end->toDateString())
            ->whereHas('lines.account', function ($query) use ($memberIds): void {
                $query->whereIn('team_id', $memberIds)->where(fn ($cash) => $cash->where('account_number', 1000)->orWhereIn('account_type', ['bank', 'cash']));
            })->exists();

        return [
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'members' => $members,
            'combined' => $combined,
            'eliminations' => ['operating' => '0.00', 'investing' => '0.00', 'financing' => '0.00'],
            'consolidated' => $combined,
            'currency' => $currencies[0] ?? null,
            'classification_complete' => $complete && ! $intercompanyCash,
            'intercompany_cash_review_required' => $intercompanyCash,
            'reconciled' => $reconciled,
        ];
    }

    /**
     * Signed, normal-balance sum of posted intercompany lines: lines on a member
     * account of one of $accountTypes whose entry is tagged with a fellow-member
     * counterparty. This is exactly the portion of the combined totals that is
     * internal to the group, so subtracting it removes the double-count.
     *
     * @param  array<int, int>  $memberIds
     * @param  array<int, string>  $accountTypes
     */
    private function intercompanyBalance(array $memberIds, array $accountTypes, ?Carbon $start, Carbon $end): float
    {
        if ($memberIds === []) {
            return 0.0;
        }

        $lines = JournalEntryLine::query()
            ->whereHas('journalEntry', function ($q) use ($memberIds, $start, $end): void {
                $q->where('is_posted', true)
                    ->whereIn('counterparty_team_id', $memberIds)
                    ->where('entry_date', '<=', $end);
                if ($start instanceof Carbon) {
                    $q->where('entry_date', '>=', $start);
                }
            })
            ->whereHas('account', fn ($q) => $q->whereIn('team_id', $memberIds)->whereIn('account_type', $accountTypes))
            ->with('account')
            ->get();

        $total = 0.0;
        foreach ($lines as $line) {
            $debitNormal = in_array($line->account->account_type, self::DEBIT_NORMAL, true);
            $total += $debitNormal
                ? (float) $line->debit_amount - (float) $line->credit_amount
                : (float) $line->credit_amount - (float) $line->debit_amount;
        }

        return $total;
    }

    /**
     * @return list<int>
     */
    private function memberIds(ConsolidationGroup $group): array
    {
        return $group->members()->pluck('teams.id')->map(fn ($v): int => (int) $v)->all();
    }

    private function statements(): FinancialStatementService
    {
        return app(FinancialStatementService::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\BankStatement;
use App\Models\JournalEntryLine;
use App\Models\Transaction;
use App\Support\PersistedTeamAccess;
use DomainException;

final class BankLedgerReconciliation
{
    public function __construct(private readonly FinancialReportSnapshot $snapshot) {}

    /** @return array<string, mixed> */
    public function review(int $statementId): array
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        abort_if($teamId === null, 403);

        return $this->snapshot->read([$teamId], function () use ($statementId, $teamId): array {
            $statement = BankStatement::query()->where('team_id', $teamId)->whereKey($statementId)->sharedLock()->firstOrFail();
            $account = Account::query()->where('team_id', $teamId)->with('currency')->find($statement->account_id);
            $currency = $account?->currency;
            if ($account === null || $account->normal_balance !== 'debit' || $currency === null
                || (! in_array($account->account_type, ['bank', 'cash'], true)
                    && ! ($account->account_type === 'asset' && (int) $account->account_number === 1000))
                || self::amount($account->getRawOriginal('opening_balance') ?? '0.00') !== '0.00') {
                throw new DomainException('Review requires a currency-denominated cash account with its opening balance posted in the ledger.');
            }

            $cutoff = $statement->statement_date;
            $start = $cutoff->copy()->startOfMonth()->toDateString();
            $end = $cutoff->toDateString();
            // The preview uses a month-to-cutoff window. Another same-account
            // cutoff is a prompt to check overlap, not proof of duplicate activity.
            $sameMonthStatements = BankStatement::query()
                ->where('team_id', $teamId)->where('account_id', $account->getKey())
                ->whereKeyNot($statementId)
                ->where('statement_date', '>=', $start)
                ->where('statement_date', '<', $cutoff->copy()->startOfMonth()->addMonth()->toDateString())
                ->count();
            $credits = $debits = '0.00';
            $statementRows = $outOfPeriod = [];
            $rows = Transaction::query()->where('bank_statement_id', $statementId)->where('account_id', $account->getKey())
                ->where('team_id', $teamId)->orderBy('transaction_id')->get();
            foreach ($rows as $row) {
                $date = $row->transaction_date->toDateString();
                if ($date < $start || $date > $end) {
                    $outOfPeriod[] = $row->getKey();

                    continue;
                }
                if ($row->currency_id !== null && (int) $row->currency_id !== (int) $currency->getKey()) {
                    throw new DomainException('The statement contains a different currency from the cash account.');
                }
                $amount = self::amount($row->getRawOriginal('amount'));
                if (bccomp($amount, '0.00', 2) > 0) {
                    $credits = bcadd($credits, $amount, 2);
                } else {
                    $debits = bcsub($debits, $amount, 2);
                }
                $statementRows[$date.'|'.$amount][] = ['transaction_id' => $row->getKey(), 'date' => $date, 'amount' => $amount];
            }

            $opening = $bookMovement = '0.00';
            $ledgerRows = [];
            $lines = JournalEntryLine::query()->where('journal_entry_lines.account_id', $account->getKey())
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
                ->where('journal_entries.team_id', $teamId)->where('journal_entries.is_posted', true)
                ->whereDate('journal_entries.entry_date', '<=', $end)
                ->orderBy('journal_entry_lines.id')
                ->select(['journal_entry_lines.*', 'journal_entries.entry_date as cash_date', 'journal_entries.cash_flow_activity'])
                ->cursor();
            foreach ($lines as $line) {
                $amount = bcsub(self::amount($line->getRawOriginal('debit_amount')), self::amount($line->getRawOriginal('credit_amount')), 2);
                $date = substr((string) $line->getRawOriginal('cash_date'), 0, 10);
                if ($date < $start) {
                    $opening = bcadd($opening, $amount, 2);

                    continue;
                }
                $bookMovement = bcadd($bookMovement, $amount, 2);
                $ledgerRows[$date.'|'.$amount][] = ['journal_id' => (int) $line->journal_entry_id,
                    'line_id' => $line->getKey(), 'date' => $date, 'amount' => $amount, 'activity' => $line->getRawOriginal('cash_flow_activity')];
            }

            $matches = $ambiguous = $unmatched = $uncleared = [];
            $cleared = '0.00';
            foreach ($statementRows as $key => $items) {
                $candidates = $ledgerRows[$key] ?? [];
                if (count($items) === 1 && count($candidates) === 1) {
                    $matches[] = ['statement' => $items[0], 'ledger' => $candidates[0]];
                    $cleared = bcadd($cleared, $candidates[0]['amount'], 2);
                    unset($ledgerRows[$key]);
                } elseif ($candidates !== []) {
                    $ambiguous[] = ['statement' => $items, 'ledger' => $candidates];
                    unset($ledgerRows[$key]);
                } else {
                    array_push($unmatched, ...$items);
                }
            }
            foreach ($ledgerRows as $items) {
                array_push($uncleared, ...$items);
            }

            $declaredCredits = self::amount($statement->getRawOriginal('total_credits'));
            $declaredDebits = self::amount($statement->getRawOriginal('total_debits'));
            $statementClosing = self::amount($statement->getRawOriginal('ending_balance'));
            $statementOpening = bcsub($statementClosing, bcsub($declaredCredits, $declaredDebits, 2), 2);
            $openingVariance = bcsub($opening, $statementOpening, 2);
            $creditVariance = bcsub($credits, $declaredCredits, 2);
            $debitVariance = bcsub($debits, $declaredDebits, 2);
            $unclearedMovement = array_reduce($uncleared, fn (string $total, array $row): string => bcadd($total, $row['amount'], 2), '0.00');
            $ledgerClosing = bcadd($opening, $bookMovement, 2);
            $residual = bcsub($ledgerClosing, bcadd($statementClosing, $unclearedMovement, 2), 2);

            return [
                'statement_id' => $statementId, 'account_id' => $account->getKey(), 'currency' => $currency->code,
                'period' => ['start' => $start, 'end' => $end],
                'statement' => ['opening_implied_by_statement' => $statementOpening, 'credits' => $credits, 'debits' => $debits, 'closing' => $statementClosing],
                'ledger' => ['opening_posted' => $opening, 'movement' => $bookMovement, 'closing' => $ledgerClosing],
                'cleared_movement' => $cleared, 'uncleared_movement' => $unclearedMovement,
                'opening_variance' => $openingVariance,
                'same_account_month_statement_count' => $sameMonthStatements, 'statement_credit_variance' => $creditVariance,
                'statement_debit_variance' => $debitVariance, 'residual_variance' => $residual,
                'matches' => $matches, 'unmatched_statement' => $unmatched, 'ambiguous' => $ambiguous,
                'uncleared_ledger' => $uncleared, 'out_of_period_statement_ids' => $outOfPeriod,
                'balanced' => $unmatched === [] && $ambiguous === [] && $outOfPeriod === []
                    && $openingVariance === '0.00' && $creditVariance === '0.00' && $debitVariance === '0.00' && $residual === '0.00',
            ];
        });
    }

    private static function amount(mixed $raw): string
    {
        if (! is_scalar($raw) || preg_match('/\A-?\d{1,18}(?:\.\d{1,2})?\z/', (string) $raw) !== 1) {
            throw new DomainException('Bank reconciliation requires exact amounts to the cent.');
        }

        return bcadd((string) $raw, '0.00', 2);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Liberu\Accounting\Consolidation\Actions\PrepareConsolidatedReport;
use Liberu\Accounting\Consolidation\Actions\RecordEliminations;
use Liberu\Accounting\Consolidation\Contracts\BookReportPreparer;
use Liberu\Accounting\Consolidation\Enums\ConsolidationStatus;
use Liberu\Accounting\Consolidation\Exceptions\InvalidConsolidation;
use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Support\TenantOwnership;
use Liberu\Accounting\GeneralLedger\Enums\JournalStatus;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Liberu\Accounting\Intercompany\Enums\ConfirmationStatus;
use Liberu\Accounting\Intercompany\Enums\TransactionStatus;
use Liberu\Accounting\Intercompany\Models\IntercompanyConfirmation;
use Liberu\Accounting\Intercompany\Models\IntercompanyReconciliation;
use Liberu\Accounting\Intercompany\Models\IntercompanyTransaction;

final class PrepareBookConsolidation implements BookReportPreparer
{
    public function __construct(
        private readonly RecordEliminations $eliminations,
        private readonly PrepareConsolidatedReport $reports,
    ) {}

    public function authorize(ConsolidationGroup $group): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->tokenCan('accounting.consolidation.write')
            && TenantOwnership::owns($actor, $group->team_id, write: true), 403);
    }

    public function prepare(ConsolidationGroup $group, array $selection): ConsolidationGroup
    {
        return DB::transaction(function () use ($group, $selection): ConsolidationGroup {
            $group = ConsolidationGroup::query()->lockForUpdate()->whereKey($group->getKey())->firstOrFail();
            $this->authorize($group);
            $bookIds = array_map('intval', $selection['book_ids']);
            sort($bookIds);
            $selection = [
                'period' => $selection['period'], 'start_date' => $selection['start_date'],
                'end_date' => $selection['end_date'], 'book_ids' => $bookIds,
                'transaction_id' => (int) $selection['transaction_id'],
                'reconciliation_id' => (int) $selection['reconciliation_id'],
            ];
            if ($group->hasBookReport()) {
                if (($group->report['selection'] ?? null) !== $selection) {
                    throw new InvalidConsolidation('The prepared book report has a different selection.');
                }

                return $group;
            }
            if ($group->status !== ConsolidationStatus::Draft || filled($group->eliminations)) {
                throw new InvalidConsolidation('Book preparation requires an unused draft group.');
            }

            $books = $this->books($group, $bookIds);
            $transaction = IntercompanyTransaction::query()->where('team_id', $group->team_id)->find($selection['transaction_id']);
            $reconciliation = IntercompanyReconciliation::query()->where('team_id', $group->team_id)->find($selection['reconciliation_id']);
            $confirmation = $this->matchedEvidence($group, $books, $transaction, $reconciliation, $selection);

            $journals = JournalEntry::query()->where('team_id', $group->team_id)
                ->whereIn('book_id', $bookIds)->whereIn('status', [JournalStatus::Posted, JournalStatus::Reversed])
                ->whereDate('entry_date', '<=', $selection['end_date'])->with('lines.account')->orderBy('id')->get();
            $elimination = $this->eliminate($books, $journals, $transaction, $reconciliation, $confirmation);
            $report = $this->summarize($books, $journals, $selection['start_date'], $elimination['lines']);
            $report += [
                'kind' => 'same_currency_books', 'period' => $selection['period'], 'currency' => $group->reporting_currency,
                'selection' => $selection, 'intercompany' => $elimination,
                'preparation' => ['actor_id' => (string) auth()->id(), 'prepared_at' => now()->toIso8601String()],
                'members' => $books->map(fn (Book $book): array => [
                    'book_id' => (int) $book->getKey(), 'entity_id' => (int) $book->legal_entity_id,
                    'journal_ids' => $journals->where('book_id', $book->getKey())->values()->modelKeys(),
                ])->values()->all(),
            ];
            $report['version'] = hash('sha256', json_encode($report, JSON_THROW_ON_ERROR));

            $this->eliminations->handle($group, $elimination);

            return $this->reports->handle($group, $report);
        });
    }

    /** @param list<int> $ids
     * @return Collection<int, Book>
     */
    private function books(ConsolidationGroup $group, array $ids): Collection
    {
        $books = Book::query()->with('legalEntity')->where('team_id', $group->team_id)->whereIn('id', $ids)->orderBy('id')->get();
        $entities = $books->map(fn (Book $book): string => (string) $book->legal_entity_id)->sort()->values()->all();
        $members = collect($group->entities ?? []);
        $references = $members->pluck('entity_ref')->map(fn ($ref): string => (string) $ref)->sort()->values()->all();
        if ($books->count() !== 2 || count(array_unique($entities)) !== 2 || $entities !== $references
            || $members->contains(fn (array $member): bool => (float) $member['ownership_percent'] !== 100.0)
            || $books->contains(fn (Book $book): bool => (int) $book->legalEntity?->team_id !== (int) $group->team_id
                || $book->legalEntity?->currency_code !== $group->reporting_currency)) {
            throw new InvalidConsolidation('Select two fully owned, same-currency member books in this workspace.');
        }

        return $books->keyBy('id');
    }

    /**
     * @param  Collection<int, Book>  $books
     * @param  array{period: string, start_date: string, end_date: string}  $selection
     *
     * @phpstan-assert IntercompanyTransaction $transaction
     * @phpstan-assert IntercompanyReconciliation $reconciliation
     */
    private function matchedEvidence(ConsolidationGroup $group, Collection $books, ?IntercompanyTransaction $transaction, ?IntercompanyReconciliation $reconciliation, array $selection): IntercompanyConfirmation
    {
        $entityRefs = $books->map(fn (Book $book): string => (string) $book->legal_entity_id)->values()->all();
        if ($transaction === null || $reconciliation === null) {
            throw new InvalidConsolidation('Intercompany evidence is unavailable for this selection.');
        }
        $date = $transaction->transaction_date->toDateString();
        if ($transaction->status !== TransactionStatus::Confirmed || $transaction->currency !== $group->reporting_currency
            || $date < $selection['start_date'] || $date > $selection['end_date']
            || $transaction->source_entity_ref === $transaction->target_entity_ref
            || ! in_array($transaction->source_entity_ref, $entityRefs, true) || ! in_array($transaction->target_entity_ref, $entityRefs, true)
            || bccomp($transaction->amount, '0', 2) <= 0 || $transaction->settlements()->exists() || $transaction->differences()->exists()
            || $reconciliation->status !== 'reconciled' || $reconciliation->transaction_count !== 1
            || $reconciliation->period_ref !== $selection['period'] || $reconciliation->entity_ref !== $transaction->source_entity_ref
            || $reconciliation->counterparty_ref !== $transaction->target_entity_ref
            || (string) ($reconciliation->metadata['transaction_id'] ?? '') !== (string) $transaction->getKey()
            || $reconciliation->source_total !== $transaction->amount || $reconciliation->counterparty_total !== $transaction->amount
            || $reconciliation->difference_total !== '0.00'
            || IntercompanyTransaction::query()->where('team_id', $group->team_id)->whereKeyNot($transaction->getKey())
                ->whereIn('source_entity_ref', $entityRefs)->whereIn('target_entity_ref', $entityRefs)
                ->whereDate('transaction_date', '<=', $selection['end_date'])->exists()) {
            throw new InvalidConsolidation('One confirmed, reconciled and unsettled same-currency transaction is required.');
        }
        $confirmations = $transaction->confirmations()->get();
        $confirmation = $confirmations->first();
        if ($confirmations->count() !== 1 || ! $confirmation instanceof IntercompanyConfirmation
            || $confirmation->status !== ConfirmationStatus::Confirmed || $confirmation->entity_ref !== $transaction->target_entity_ref
            || $confirmation->confirmed_amount !== $transaction->amount) {
            throw new InvalidConsolidation('Matching confirmation evidence is required.');
        }

        return $confirmation;
    }

    /**
     * @param  Collection<int, Book>  $books
     * @param  Collection<int, JournalEntry>  $journals
     */
    private function eliminate(Collection $books, Collection $journals, IntercompanyTransaction $transaction, IntercompanyReconciliation $reconciliation, IntercompanyConfirmation $confirmation): array
    {
        $linked = $journals->where('source_type', IntercompanyTransaction::class);
        if ($linked->count() !== 2 || $linked->pluck('book_id')->unique()->count() !== 2
            || $journals->whereIn('reversal_of_id', $linked->modelKeys())->isNotEmpty()) {
            throw new InvalidConsolidation('Exactly one unreversed intercompany journal is required in each book.');
        }
        $lines = [];
        $controlIds = [];
        foreach ($linked as $journal) {
            $source = (string) $books[$journal->book_id]->legal_entity_id === $transaction->source_entity_ref;
            $types = $source ? ['asset', 'revenue'] : ['expense', 'liability'];
            if ($journal->status !== JournalStatus::Posted || (string) $journal->source_id !== (string) $transaction->getKey()
                || $journal->entry_date->toDateString() !== $transaction->transaction_date->toDateString() || $journal->lines->count() !== 2) {
                throw new InvalidConsolidation('The posted intercompany journals do not match the selected transaction.');
            }
            foreach ($journal->lines->sortBy('id') as $line) {
                $debit = $line->debit === $transaction->amount && $line->credit === '0.00';
                $credit = $line->credit === $transaction->amount && $line->debit === '0.00';
                $category = $this->category((string) $line->account?->getRawOriginal('type'));
                if ((! $debit && ! $credit) || $types[$debit ? 0 : 1] !== $category) {
                    throw new InvalidConsolidation('Intercompany lines must match receivable/revenue and expense/payable.');
                }
                if ($category === 'asset' || $category === 'liability') {
                    $controlIds[] = (int) $line->account_id;
                }
                $lines[] = [
                    'journal_id' => (int) $journal->getKey(), 'line_id' => (int) $line->getKey(),
                    'account_code' => $line->account->code, 'debit' => $line->credit, 'credit' => $line->debit,
                ];
            }
        }
        $total = bcadd($transaction->amount, $transaction->amount, 2);
        if (count($controlIds) !== 2 || $journals->whereNotIn('id', $linked->modelKeys())->contains(
            fn (JournalEntry $journal): bool => $journal->lines->contains(fn ($line): bool => in_array((int) $line->account_id, $controlIds, true)),
        )) {
            throw new InvalidConsolidation('This report requires an open intercompany balance on dedicated accounts.');
        }

        return [
            'reference' => $reconciliation->reconciliation_ref, 'amount' => $transaction->amount,
            'transaction_id' => (int) $transaction->getKey(), 'confirmation_id' => (int) $confirmation->getKey(),
            'reconciliation_id' => (int) $reconciliation->getKey(), 'debit' => $total, 'credit' => $total, 'lines' => $lines,
        ];
    }

    /**
     * @param  Collection<int, Book>  $books
     * @param  Collection<int, JournalEntry>  $journals
     */
    private function summarize(Collection $books, Collection $journals, string $start, array $eliminations): array
    {
        $accounts = [];
        foreach ($journals as $journal) {
            foreach ($journal->lines as $line) {
                $account = $line->account;
                if ($account === null || (int) $account->legal_entity_id !== (int) $books[$journal->book_id]->legal_entity_id) {
                    throw new InvalidConsolidation('A posted line has an invalid book account.');
                }
                $code = $account->code;
                $mapping = ['name' => $account->name, 'type' => (string) $account->getRawOriginal('type'), 'normal' => $account->getRawOriginal('normal_balance')];
                $accounts[$code] ??= ['mapping' => $mapping, 'combined' => '0.00', 'period' => '0.00', 'elimination' => '0.00'];
                if ($accounts[$code]['mapping'] !== $mapping) {
                    throw new InvalidConsolidation('The same account code has incompatible book mappings.');
                }
                $amount = bcsub($line->debit, $line->credit, 2);
                $accounts[$code]['combined'] = bcadd($accounts[$code]['combined'], $amount, 2);
                if ($journal->entry_date->toDateString() >= $start) {
                    $accounts[$code]['period'] = bcadd($accounts[$code]['period'], $amount, 2);
                }
            }
        }
        foreach ($eliminations as $line) {
            $code = $line['account_code'];
            $accounts[$code]['elimination'] = bcadd($accounts[$code]['elimination'], bcsub($line['debit'], $line['credit'], 2), 2);
        }
        ksort($accounts);
        $rows = [];
        $debit = $credit = $combinedCheck = '0.00';
        $period = $asOf = array_fill_keys(['asset', 'liability', 'equity', 'revenue', 'expense', 'cost_of_goods_sold'], '0.00');
        foreach ($accounts as $code => $account) {
            $type = $this->category($account['mapping']['type']);
            $balance = bcadd($account['combined'], $account['elimination'], 2);
            $periodBalance = bcadd($account['period'], $account['elimination'], 2);
            $rows[] = ['code' => (string) $code, 'type' => $account['mapping']['type'], 'combined' => $account['combined'],
                'elimination' => $account['elimination'], 'balance' => $balance];
            $debit = bcadd($debit, bccomp($balance, '0', 2) > 0 ? $balance : '0.00', 2);
            $credit = bcsub($credit, bccomp($balance, '0', 2) < 0 ? $balance : '0.00', 2);
            $combinedCheck = bcadd($combinedCheck, $account['combined'], 2);
            $asOf[$type] = bcadd($asOf[$type], $balance, 2);
            $period[$type] = bcadd($period[$type], $periodBalance, 2);
        }
        if ($debit !== $credit || $combinedCheck !== '0.00') {
            throw new InvalidConsolidation('The source and consolidated trial balances must both balance.');
        }
        $revenue = bcsub('0', $period['revenue'], 2);
        $netIncome = fn (array $totals): string => bcsub(bcsub(bcsub('0', $totals['revenue'], 2), $totals['cost_of_goods_sold'], 2), $totals['expense'], 2);
        $liabilities = bcsub('0', $asOf['liability'], 2);
        $equity = bcsub($netIncome($asOf), $asOf['equity'], 2);

        return [
            'trial_balance' => ['accounts' => $rows, 'debit' => $debit, 'credit' => $credit],
            'profit_and_loss' => ['revenue' => $revenue, 'cost_of_goods_sold' => $period['cost_of_goods_sold'],
                'gross_profit' => bcsub($revenue, $period['cost_of_goods_sold'], 2), 'expenses' => $period['expense'], 'net_income' => $netIncome($period)],
            'balance_sheet' => ['assets' => $asOf['asset'], 'liabilities' => $liabilities, 'equity' => $equity,
                'balance_check' => bcsub(bcsub($asOf['asset'], $liabilities, 2), $equity, 2)],
        ];
    }

    private function category(string $type): string
    {
        return match ($type) {
            'asset', 'bank', 'cash', 'current_asset', 'fixed_asset' => 'asset',
            'liability', 'current_liability', 'long_term_liability' => 'liability',
            'equity', 'revenue', 'expense', 'cost_of_goods_sold' => $type,
            default => throw new InvalidConsolidation('A source account type has no supported statement mapping.'),
        };
    }
}

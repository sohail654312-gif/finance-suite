<?php

declare(strict_types=1);

namespace Tests\Support;

use const JSON_THROW_ON_ERROR;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

final class ComparativeStatementReplay
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function run(TestCase $test, User $reader, int $bookId, int $revenueId, int $expenseId): array
    {
        Sanctum::actingAs($reader, ['accounting.financial-statements.read']);
        $periods = [
            'current' => [ComparativeStatementFixture::CurrentStart, ComparativeStatementFixture::CurrentEnd],
            'comparative' => [ComparativeStatementFixture::PriorStart, ComparativeStatementFixture::PriorEnd],
        ];
        $filterCases = [
            'unfiltered' => [[], 25625, 21447],
            'department' => [['department' => 'north'], 17539, 15038],
            'project' => [['project' => 'launch'], 21883, 17616],
            'intersection' => [['department' => 'north', 'project' => 'launch'], 15812, 12425],
            'no match' => [['department' => 'south', 'project' => 'support'], 0, 0],
        ];

        $results = [];
        foreach ($filterCases as $case => [$filter, $current, $prior]) {
            $query = ['book_id' => $bookId, 'start_date' => $periods['current'][0], 'end_date' => $periods['current'][1],
                'comparative_start_date' => $periods['comparative'][0], 'comparative_end_date' => $periods['comparative'][1], 'dimensions' => $filter];
            $statement = $test->getJson('/api/v1/accounting/financial-statements/comparative?'.http_build_query($query))
                ->assertOk()->assertJsonPath('data.type', 'comparative')->json('data');
            $results[$case]['statement'] = $statement;
            foreach ($periods as $side => [$start, $end]) {
                $period = $statement[$side];
                $expectedNet = $side === 'current' ? $current : $prior;
                Assert::assertSame(['start_date' => $start, 'end_date' => $end], $period['period']);
                Assert::assertSame($filter, $period['dimensions']);
                Assert::assertSame($expectedNet, self::cents($period['net_income']), $case.' '.$side);
                $totals = [];
                foreach (['revenue' => $revenueId, 'expenses' => $expenseId] as $type => $accountId) {
                    $query = ['book_id' => $bookId, 'account_id' => $accountId, 'start_date' => $start, 'end_date' => $end, 'dimensions' => $filter];
                    $details = $test->getJson('/api/v1/accounting/financial-statements/drill-through?'.http_build_query($query))->assertOk()->json('data');
                    $expected = self::postedRows($bookId, $accountId, $start, $end, $filter);
                    $rows = array_map(self::line(...), $details);
                    Assert::assertSame($expected, $rows, $case.' '.$side.' '.$type);
                    $signed = array_sum(array_column($expected, 'credit_cents')) - array_sum(array_column($expected, 'debit_cents'));
                    $totals[$type] = $type === 'revenue' ? $signed : -$signed;
                    Assert::assertSame($totals[$type], self::cents($period[$type]['total']));
                    Assert::assertSame($expected === [] ? [] : [$accountId], array_column($period[$type]['accounts'], 'account_id'));
                    $results[$case][$side][$type] = $rows;
                }
                Assert::assertSame($expectedNet, $totals['revenue'] - $totals['expenses']);
            }
            Assert::assertSame($current - $prior, self::cents($statement['current']['net_income']) - self::cents($statement['comparative']['net_income']));
        }

        return $results;
    }

    /**
     * @param  array<string, string>  $filter
     * @return list<array<string, mixed>>
     */
    private static function postedRows(int $bookId, int $accountId, string $start, string $end, array $filter): array
    {
        // Apply the filter to decoded persisted rows so the oracle does not share
        // the statement query's database JSON predicate.
        return DB::table('accounting_journal_entries as j')
            ->join('accounting_journal_lines as l', 'l.journal_entry_id', '=', 'j.id')
            ->where('j.book_id', $bookId)->where('l.account_id', $accountId)->where('j.status', 'posted')
            ->whereDate('j.entry_date', '>=', $start)->whereDate('j.entry_date', '<=', $end)
            ->orderBy('j.entry_date')->orderBy('j.id')->orderBy('l.id')
            ->get(['j.id as journal_id', 'j.entry_number', 'j.entry_date', 'j.description', 'l.debit', 'l.credit', 'l.description as line_description', 'l.dimensions'])
            ->map(static fn (object $row): array => self::line((array) $row))
            ->filter(static fn (array $row): bool => array_intersect_assoc($filter, $row['dimensions'] ?? []) === $filter)
            ->values()->all();
    }

    /** @param array<string, mixed> $row */
    private static function line(array $row): array
    {
        return [
            'journal_id' => (int) $row['journal_id'], 'entry_number' => $row['entry_number'], 'entry_date' => substr((string) $row['entry_date'], 0, 10),
            'description' => $row['description'], 'line_description' => $row['line_description'],
            'debit_cents' => self::cents($row['debit']), 'credit_cents' => self::cents($row['credit']),
            'dimensions' => is_string($row['dimensions']) ? json_decode($row['dimensions'], true, flags: JSON_THROW_ON_ERROR) : $row['dimensions'],
        ];
    }

    private static function cents(int|float|string $amount): int
    {
        return (int) bcmul((string) $amount, '100', 0);
    }

    /**
     * Record the state of the populated ledger and identity evidence in stable primary key order.
     *
     * @return array<string, array{int, string}>
     */
    public static function digests(): array
    {
        $tables = [
            'users', 'teams', 'team_user', 'accounting_legal_entities', 'accounting_books', 'accounting_chart_accounts',
            'accounting_fiscal_calendars', 'accounting_periods', 'accounting_journal_entries', 'accounting_journal_lines',
        ];

        $digests = [];
        foreach ($tables as $table) {
            $rows = DB::table($table)->orderBy('id')->get();
            $digests[$table] = [$rows->count(), hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        }

        return $digests;
    }
}

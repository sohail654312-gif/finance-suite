<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Services\TeamManagementService;
use DateTimeImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Liberu\Accounting\GeneralLedger\Queries\AccountBalances;
use Liberu\Accounting\Intercompany\Actions\ConfirmTransaction;
use Liberu\Accounting\Intercompany\Actions\CreateCounterparty;
use Liberu\Accounting\Intercompany\Actions\CreateTransaction;
use Liberu\Accounting\Intercompany\Actions\ReconcileIntercompany;
use Liberu\Accounting\Intercompany\Models\IntercompanyTransaction;
use Liberu\Accounting\MultiCurrency\Actions\RecordExchangeRate;
use Tests\TestCase;

final class BookConsolidationAcceptance
{
    public static function run(TestCase $test): void
    {
        Http::preventStrayRequests();
        $test->travelTo(new DateTimeImmutable('2026-07-02T09:00:00Z'));
        $owner = User::factory()->create();
        $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $reviewer = User::factory()->create(['current_team_id' => $team->getKey()]);
        $viewer = User::factory()->create(['current_team_id' => $team->getKey()]);
        $team->users()->attach($reviewer, ['role' => 'accountant']);
        $team->users()->attach($viewer, ['role' => 'viewer']);
        $outsider = User::factory()->create();
        $outsideTeam = app(TeamManagementService::class)->createPersonalTeamForUser($outsider);

        $abilities = ['accounting.consolidation.read', 'accounting.consolidation.write', 'accounting.periods.write',
            'accounting.general-ledger.write', 'accounting.financial-statements.read'];
        $login = function (User $user) use ($abilities, $test): void {
            Auth::forgetGuards();
            $test->withToken($user->createToken('synthetic-book-consolidation', $abilities)->plainTextToken);
        };

        $start = '2026-06-01';
        $end = '2026-06-30';
        $internalDate = '2026-06-26';
        $path = '/api/v1/accounting/consolidation';
        $book = function (int $teamId, string $suffix) use ($test, $start, $end): array {
            $entity = LegalEntity::create(['team_id' => $teamId, 'name' => 'Synthetic consolidation '.$suffix,
                'currency_code' => 'PKR', 'accounting_basis' => 'accrual']);
            $book = Book::create(['legal_entity_id' => $entity->getKey(), 'name' => 'Consolidation book '.$suffix,
                'code' => 'CONSOL-'.$suffix, 'accounting_basis' => 'accrual']);
            $test->postJson('/api/v1/accounting/accounting-periods/periods',
                ['book_id' => $book->getKey(), 'starts_on' => $start, 'ends_on' => $end])->assertCreated();
            $accounts = [];
            foreach ([
                ['cash', '1000', 'asset', 'debit'], ['intercompany_ar', '1100', 'asset', 'debit'],
                ['intercompany_ap', '2000', 'liability', 'credit'], ['capital', '3000', 'equity', 'credit'],
                ['revenue', '4000', 'revenue', 'credit'], ['expense', '5000', 'expense', 'debit'],
            ] as [$name, $code, $type, $normal]) {
                $accounts[$name] = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => $code, 'name' => $name,
                    'type' => $type, 'normal_balance' => $normal])->getKey();
            }

            return [$entity, $book, $accounts];
        };

        $draft = fn (array $source, string $number, string $date, string $debit, string $credit, string $amount, array $link = []): JournalEntry => app(CreateJournal::class)
            ->handle($link + ['book_id' => $source[1]->getKey(), 'entry_number' => 'CONS-'.$number, 'entry_date' => $date], [
                ['account_id' => $source[2][$debit], 'debit' => $amount],
                ['account_id' => $source[2][$credit], 'credit' => $amount],
            ]);
        $post = function (JournalEntry $journal, User $actor) use ($test): int {
            $test->postJson('/api/v1/accounting/general-ledger/'.$journal->getKey().'/post')->assertOk();
            expect($journal->refresh()->isBalanced())->toBeTrue()->and($journal->posted_by)->toBe((string) $actor->getKey());

            return $journal->getKey();
        };
        $group = fn (string $ref): int => $test->postJson($path, ['group_ref' => $ref, 'name' => $ref, 'reporting_currency' => 'PKR'])
            ->assertCreated()->json('data.id');

        $login($outsider);
        $outside = $book($outsideTeam->getKey(), 'OUTSIDE');
        $post($draft($outside, 'OUTSIDE', $start, 'cash', 'capital', '99999.00'), $outsider);
        $foreignGroup = $group('Synthetic separate workspace');
        $foreignBefore = ConsolidationGroup::findOrFail($foreignGroup)->getRawOriginal();

        $login($owner);
        $a = $book($team->getKey(), 'A');
        $b = $book($team->getKey(), 'B');
        $rate = app(RecordExchangeRate::class)->handle(['team_id' => $team->getKey(), 'from_currency' => 'USD',
            'to_currency' => 'PKR', 'rate_date' => $end, 'rate' => '280.125', 'source' => 'synthetic']);
        expect($rate->fresh()->rate)->toBe('280.1250000000');

        $pair = ['team_id' => $team->getKey(), 'entity_ref' => (string) $a[0]->getKey(), 'counterparty_ref' => (string) $b[0]->getKey()];
        $counterparty = app(CreateCounterparty::class)->handle($pair + ['name' => 'Synthetic internal services', 'default_currency' => 'PKR']);
        $transaction = app(CreateTransaction::class)->handle($counterparty, ['team_id' => $team->getKey(),
            'transaction_ref' => 'CONS-PAIR', 'source_entity_ref' => $pair['entity_ref'], 'target_entity_ref' => $pair['counterparty_ref'],
            'transaction_type' => 'service', 'description' => 'Synthetic internal service',
            'currency' => 'PKR', 'amount' => '125.03', 'transaction_date' => $internalDate]);
        $link = ['source_type' => IntercompanyTransaction::class, 'source_id' => (string) $transaction->getKey()];
        $aJournals = [
            $post($draft($a, 'A-OPEN', $start, 'cash', 'capital', '1000.00'), $owner),
            $post($draft($a, 'A-EXTERNAL', '2026-06-20', 'cash', 'revenue', '300.10'), $owner),
            $post($draft($a, 'A-PAIR', $internalDate, 'intercompany_ar', 'revenue', '125.03', $link), $owner),
        ];
        $bJournals = [
            $post($draft($b, 'B-OPEN', $start, 'cash', 'capital', '500.00'), $owner),
            $post($draft($b, 'B-EXTERNAL', '2026-06-21', 'expense', 'cash', '80.05'), $owner),
            $post($draft($b, 'B-PAIR', $internalDate, 'expense', 'intercompany_ap', '125.03', $link), $owner),
        ];
        $draft($b, 'B-DRAFT', $end, 'expense', 'cash', '999.00');

        $bal = fn (array $member): array => array_column(app(AccountBalances::class)->handle($member[1]->getKey(), $end), 'balance', 'account_id');
        $aBalances = $bal($a);
        $bBalances = $bal($b);
        expect($aBalances[$a[2]['intercompany_ar']])->toBe('125.03')->and($bBalances[$b[2]['intercompany_ap']])->toBe('-125.03');

        $statements = '/api/v1/accounting/financial-statements';
        $aQuery = '?book_id='.$a[1]->getKey();
        $bQuery = '?book_id='.$b[1]->getKey();
        $periodQuery = '&start_date='.$start.'&end_date='.$end;
        $aIncome = $test->getJson($statements.'/profit-and-loss'.$aQuery.$periodQuery)->assertOk()
            ->assertJsonPath('data.revenue.total', 425.13)->json('data');
        $bIncome = $test->getJson($statements.'/profit-and-loss'.$bQuery.$periodQuery)->assertOk()
            ->assertJsonPath('data.expenses.total', 205.08)->json('data');
        $aSheet = $test->getJson($statements.'/balance-sheet'.$aQuery.'&as_of_date='.$end)->assertOk()
            ->assertJsonPath('data.assets.total', 1425.13)->assertJsonPath('data.balance_check', 0)->json('data');
        $bSheet = $test->getJson($statements.'/balance-sheet'.$bQuery.'&as_of_date='.$end)->assertOk()
            ->assertJsonPath('data.assets.total', 419.95)->assertJsonPath('data.liabilities.total', 125.03)
            ->assertJsonPath('data.balance_check', 0)->json('data');

        $groupId = $group('Synthetic group A and B');
        $groupPath = $path.'/'.$groupId;
        foreach ([$a, $b] as [$entity]) {
            $test->postJson($groupPath.'/entities', ['entity_ref' => (string) $entity->getKey(), 'ownership_percent' => 100])->assertOk();
        }
        $test->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $groupId);
        $period = '2026-06';
        $reconcile = fn (string $ref, string $amount) => app(ReconcileIntercompany::class)->handle($pair + [
            'reconciliation_ref' => $ref, 'period_ref' => $period, 'transaction_count' => 1,
            'source_total' => '125.03', 'counterparty_total' => $amount,
            'actor_ref' => (string) $reviewer->getKey(), 'metadata' => ['transaction_id' => $transaction->getKey()],
        ]);
        $reconciliation = $reconcile('CONS-ZERO', '125.03');
        $variance = $reconcile('CONS-VARIANCE', '125.00');

        $selection = ['period' => $period, 'start_date' => $start, 'end_date' => $end,
            'book_ids' => [$a[1]->getKey(), $b[1]->getKey()], 'transaction_id' => $transaction->getKey(),
            'reconciliation_id' => $reconciliation->getKey()];
        $snapshot = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), ['accounting_journal_entries', 'accounting_journal_lines', 'accounting_chart_accounts']);
        $sourceBefore = $snapshot();
        $draftGroup = ConsolidationGroup::findOrFail($groupId)->getRawOriginal();
        $test->postJson($groupPath.'/publish')->assertUnprocessable();
        $test->postJson($groupPath.'/prepare', $selection)->assertUnprocessable();

        $login($reviewer);
        $transaction = app(ConfirmTransaction::class)->handle($transaction, $pair['counterparty_ref'], true);
        $confirmation = $transaction->confirmations()->sole();
        expect($confirmation->confirmed_amount)->toBe('125.03')
            ->and($reconciliation->difference_total)->toBe('0.00');

        $login($owner);
        $test->postJson($groupPath.'/prepare', array_replace($selection, ['reconciliation_id' => $variance->getKey()]))->assertUnprocessable();
        $test->postJson($groupPath.'/prepare', array_replace($selection, ['book_ids' => [$a[1]->getKey(), $outside[1]->getKey()]]))
            ->assertUnprocessable();
        expect(ConsolidationGroup::findOrFail($groupId)->getRawOriginal())->toBe($draftGroup)->and($snapshot())->toBe($sourceBefore);

        // An unknown evidence reference must not freeze a draft as ready.
        $test->postJson($groupPath.'/prepare', array_replace($selection, ['reconciliation_id' => 2000000000]))
            ->assertUnprocessable()->assertJsonPath('errors.report.0', 'Intercompany evidence is unavailable for this selection.');

        $account = Account::findOrFail($b[2]['capital']);
        $scopes = $account->getAllGlobalScopes();
        try {
            Account::addGlobalScope('unavailableAccount', fn ($query) => $query->whereKeyNot($account->getKey()));
            $test->postJson($groupPath.'/prepare', $selection)->assertUnprocessable()
                ->assertJsonPath('errors.report.0', 'A posted line has an invalid book account.');
        } finally {
            $account->setAllGlobalScopes($scopes);
        }
        expect($snapshot())->toBe($sourceBefore)
            ->and(ConsolidationGroup::findOrFail($groupId)->getRawOriginal())->toBe($draftGroup);

        // Exercise normal, synthetic bookkeeping inputs in independent savepoints,
        // then restore the original fixture for the successful acceptance path.
        DB::beginTransaction();
        try {
            $post($draft($a, 'A-OTHER-AR', $end, 'intercompany_ar', 'revenue', '10.00'), $owner);
            $beforeRejectedReport = $snapshot();
            $test->postJson($groupPath.'/prepare', $selection)->assertUnprocessable()
                ->assertJsonPath('errors.report.0', 'This report requires an open intercompany balance on dedicated accounts.');
            expect($snapshot())->toBe($beforeRejectedReport)
                ->and(ConsolidationGroup::findOrFail($groupId)->getRawOriginal())->toBe($draftGroup);
        } finally {
            DB::rollBack();
        }

        DB::beginTransaction();
        try {
            Account::findOrFail($b[2]['cash'])->update(['name' => 'Different synthetic cash mapping']);
            $beforeRejectedReport = $snapshot();
            $test->postJson($groupPath.'/prepare', $selection)->assertUnprocessable()
                ->assertJsonPath('errors.report.0', 'The same account code has incompatible book mappings.');
            expect($snapshot())->toBe($beforeRejectedReport)
                ->and(ConsolidationGroup::findOrFail($groupId)->getRawOriginal())->toBe($draftGroup);
        } finally {
            DB::rollBack();
        }

        $rejectedScenarios = [
            'Book preparation requires an unused draft group.' => function () use ($groupId): void {
                ConsolidationGroup::findOrFail($groupId)->forceFill(['eliminations' => ['synthetic_reconciliation' => true]])->saveOrFail();
            },
            'Matching confirmation evidence is required.' => function () use ($confirmation): void {
                DB::table($confirmation->getTable())->where($confirmation->getKeyName(), $confirmation->getKey())->delete();
            },
            'Exactly one unreversed intercompany journal is required in each book.' => function () use ($post, $draft, $a, $internalDate, $link, $owner): void {
                $post($draft($a, 'A-DUPLICATE-PAIR', $internalDate, 'intercompany_ar', 'revenue', '125.03', $link), $owner);
            },
            'The posted intercompany journals do not match the selected transaction.' => static function () use ($aJournals): void {
                DB::table('accounting_journal_entries')->where('id', $aJournals[2])->update(['entry_date' => '2026-06-25']);
            },
            'Intercompany lines must match receivable/revenue and expense/payable.' => static function () use ($aJournals): void {
                DB::table('accounting_journal_lines')->where('journal_entry_id', $aJournals[2])->where('debit', '>', 0)->update(['debit' => '124.03']);
                DB::table('accounting_journal_lines')->where('journal_entry_id', $aJournals[2])->where('credit', '>', 0)->update(['credit' => '124.03']);
            },
            'The source and consolidated trial balances must both balance.' => static function () use ($aJournals): void {
                DB::table('accounting_journal_lines')->where('journal_entry_id', $aJournals[1])->where('debit', '>', 0)->update(['debit' => '300.09']);
            },
        ];
        foreach ($rejectedScenarios as $message => $arrange) {
            DB::beginTransaction();
            try {
                $arrange();
                $beforeRejectedReport = $snapshot();
                $beforeRejectedGroup = ConsolidationGroup::findOrFail($groupId)->getRawOriginal();
                $test->postJson($groupPath.'/prepare', $selection)->assertUnprocessable()->assertJsonPath('errors.report.0', $message);
                expect($snapshot())->toBe($beforeRejectedReport)
                    ->and(ConsolidationGroup::findOrFail($groupId)->getRawOriginal())->toBe($beforeRejectedGroup);
            } finally {
                DB::rollBack();
            }
        }

        expect($snapshot())->toBe($sourceBefore)
            ->and(ConsolidationGroup::findOrFail($groupId)->getRawOriginal())->toBe($draftGroup);

        $prepared = $test->postJson($groupPath.'/prepare', $selection)->assertOk()->assertJsonPath('data.status', 'ready')->json('data');
        $report = $prepared['report'];
        $trial = collect($report['trial_balance']['accounts'])->keyBy('code');
        $expected = [
            '1000' => ['1720.05', '0.00', '1720.05'], '1100' => ['125.03', '-125.03', '0.00'],
            '2000' => ['-125.03', '125.03', '0.00'], '3000' => ['-1500.00', '0.00', '-1500.00'],
            '4000' => ['-425.13', '125.03', '-300.10'], '5000' => ['205.08', '-125.03', '80.05'],
        ];
        expect($trial)->toHaveCount(count($expected));
        foreach ($expected as $code => $amounts) {
            $row = $trial[$code];
            $accountIndexes = ['1000' => 'cash', '1100' => 'intercompany_ar', '2000' => 'intercompany_ap',
                '3000' => 'capital', '4000' => 'revenue', '5000' => 'expense'];
            $combined = bcadd($aBalances[$a[2][$accountIndexes[$code]]] ?? '0.00', $bBalances[$b[2][$accountIndexes[$code]]] ?? '0.00', 2);
            expect([$row['combined'], $row['elimination'], $row['balance']])->toBe($amounts)->and($row['combined'])->toBe($combined)
                ->and(bcadd($row['combined'], $row['elimination'], 2))->toBe($row['balance']);
        }
        $total = static fn (float|int $amount): string => number_format($amount, 2, '.', '');
        expect($report['preparation'])->toBe(['actor_id' => (string) $owner->getKey(), 'prepared_at' => '2026-07-02T09:00:00+00:00'])
            ->and($report['currency'])->toBe('PKR')->and($report['trial_balance']['debit'])->toBe('1800.10')
            ->and($report['trial_balance']['credit'])->toBe('1800.10')
            ->and($report['profit_and_loss'])->toBe(['revenue' => '300.10', 'cost_of_goods_sold' => '0.00',
                'gross_profit' => '300.10', 'expenses' => '80.05', 'net_income' => '220.05'])
            ->and($report['balance_sheet'])->toBe(['assets' => '1720.05', 'liabilities' => '0.00', 'equity' => '1720.05', 'balance_check' => '0.00'])
            ->and(bcadd($total($aIncome['net_income']), $total($bIncome['net_income']), 2))->toBe($report['profit_and_loss']['net_income'])
            ->and(bcsub(bcadd($total($aSheet['assets']['total']), $total($bSheet['assets']['total']), 2), '125.03', 2))->toBe($report['balance_sheet']['assets'])
            ->and(bcsub($total($bSheet['liabilities']['total']), '125.03', 2))->toBe($report['balance_sheet']['liabilities'])
            ->and(bcadd($total($aSheet['equity']['total']), $total($bSheet['equity']['total']), 2))->toBe($report['balance_sheet']['equity']);

        $elimination = $report['intercompany'];
        expect($elimination['amount'])->toBe('125.03')->and($elimination['debit'])->toBe('250.06')->and($elimination['credit'])->toBe('250.06')
            ->and($elimination['transaction_id'])->toBe($transaction->getKey())->and($elimination['confirmation_id'])->toBe($confirmation->getKey())
            ->and($elimination['reconciliation_id'])->toBe($reconciliation->getKey())
            ->and($prepared['eliminations'])->toBe([$elimination])
            ->and(array_column($elimination['lines'], 'journal_id'))->toBe([$aJournals[2], $aJournals[2], $bJournals[2], $bJournals[2]])
            ->and(array_column($report['members'], 'journal_ids'))->toBe([$aJournals, $bJournals]);
        $sourceLines = DB::table('accounting_journal_lines')->whereIn('journal_entry_id', [$aJournals[2], $bJournals[2]])->orderBy('id')->get();
        foreach ($elimination['lines'] as $index => $line) {
            expect($line['line_id'])->toBe($sourceLines[$index]->id)
                ->and($line['debit'])->toBe($total((float) $sourceLines[$index]->credit))
                ->and($line['credit'])->toBe($total((float) $sourceLines[$index]->debit));
        }

        $test->postJson($groupPath.'/prepare', array_replace($selection, ['book_ids' => array_reverse($selection['book_ids'])]))
            ->assertOk()->assertJsonPath('data.report', $report);
        $test->postJson($groupPath.'/prepare', array_replace($selection, ['start_date' => '2026-06-02']))->assertUnprocessable();
        $test->postJson($groupPath.'/prepare', ['period' => $period])->assertUnprocessable();
        $test->postJson($groupPath.'/entities', ['entity_ref' => (string) $a[0]->getKey(), 'ownership_percent' => 100])->assertUnprocessable();

        $login($outsider);
        $test->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $foreignGroup);
        $test->postJson($groupPath.'/publish')->assertNotFound();
        $login($viewer);
        $test->postJson($groupPath.'/publish')->assertForbidden();

        $login($reviewer);
        $test->getJson($path)->assertOk()->assertJsonPath('data.0.report', $report)->assertJsonPath('data.0.status', 'ready');
        $test->postJson($groupPath.'/publish', ['translation' => ['rate_id' => $rate->getKey()]])->assertUnprocessable();
        $published = $test->postJson($groupPath.'/publish')->assertOk()->assertJsonPath('data.status', 'reported')
            ->assertJsonPath('data.report.version', $report['version'])
            ->assertJsonPath('data.report.publication.actor_id', (string) $reviewer->getKey())
            ->assertJsonPath('data.report.publication.published_at', '2026-07-02T09:00:00+00:00')->json('data');
        expect($published['report'])->toBe($report + ['publication' => $published['report']['publication']])
            ->and($published['translation'])->toBe([]);
        $test->travelTo(new DateTimeImmutable('2026-07-03T09:00:00Z'));
        $login($owner);
        $test->postJson($groupPath.'/publish')->assertOk()->assertJsonPath('data', $published);
        $test->postJson($groupPath.'/prepare', $selection)->assertOk()->assertJsonPath('data', $published);
        $test->getJson($path)->assertOk()->assertJsonPath('data.0', $published);
        expect($snapshot())->toBe($sourceBefore)->and(ConsolidationGroup::findOrFail($foreignGroup)->getRawOriginal())->toBe($foreignBefore);
    }
}

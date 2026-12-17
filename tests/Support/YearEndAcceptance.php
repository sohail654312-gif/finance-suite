<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Services\TeamManagementService;
use DateTimeImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Liberu\Accounting\AuditSupport\Actions\SubmitAuditRequest;
use Liberu\Accounting\AuditSupport\Models\AuditRequest;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\Depreciation\Actions\CreateDepreciationSchedule;
use Liberu\Accounting\Depreciation\Actions\PostDepreciationRun;
use Liberu\Accounting\Depreciation\Actions\RunDepreciation;
use Liberu\Accounting\Depreciation\Exceptions\InvalidDepreciation;
use Liberu\Accounting\FixedAssets\Actions\AcquireAsset;
use Liberu\Accounting\FixedAssets\Actions\CapitalizeAsset;
use Liberu\Accounting\FixedAssets\Actions\CreateCategory;
use Liberu\Accounting\FixedAssets\Exceptions\InvalidAsset;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Actions\PostJournal;
use Liberu\Accounting\GeneralLedger\Actions\ReverseJournal;
use Liberu\Accounting\GeneralLedger\Enums\JournalStatus;
use Liberu\Accounting\GeneralLedger\Exceptions\InvalidJournal;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Liberu\Accounting\GeneralLedger\Queries\AccountBalances;
use Liberu\Accounting\Periods\Exceptions\InvalidPeriodTransition;
use Liberu\Accounting\Periods\Models\AccountingPeriod;
use Liberu\Accounting\YearEnd\Actions\AddYearEndAdjustment;
use Liberu\Accounting\YearEnd\Actions\LockYearEnd;
use Liberu\Accounting\YearEnd\Exceptions\InvalidYearEnd;
use Liberu\Accounting\YearEnd\Models\YearEndPeriod;
use Tests\TestCase;

final class YearEndAcceptance
{
    public static function run(TestCase $test): void
    {
        Http::preventStrayRequests();
        $test->travelTo(new DateTimeImmutable('2026-12-31T09:00:00Z'));
        $owner = User::factory()->create();
        $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $accountant = User::factory()->create(['current_team_id' => $team->getKey()]);
        $viewer = User::factory()->create(['current_team_id' => $team->getKey()]);
        $team->users()->attach($accountant, ['role' => 'accountant']);
        $team->users()->attach($viewer, ['role' => 'viewer']);
        $outsider = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($outsider);

        $abilities = ['accounting.core.write', 'accounting.periods.read', 'accounting.periods.write', 'accounting.general-ledger.write',
            'accounting.financial-statements.read', 'accounting.year-end.read', 'accounting.year-end.write',
            'accounting.audit-support.read', 'accounting.audit-support.write'];
        $token = fn (User $user): string => $user->createToken('synthetic-year-end', $abilities)->plainTextToken;
        $ownerToken = $token($owner);
        $accountantToken = $token($accountant);
        $viewerToken = $viewer->createToken('synthetic-year-end-viewer',
            ['accounting.periods.read', 'accounting.periods.write', 'accounting.audit-support.read', 'accounting.year-end.read'])->plainTextToken;
        $outsiderToken = $token($outsider);
        $login = function (string $value) use ($test): void {
            Auth::forgetGuards();
            $test->withToken($value);
        };
        $login($accountantToken);

        $entity = LegalEntity::create(['team_id' => $team->getKey(), 'name' => 'Synthetic PKR year end', 'currency_code' => 'PKR', 'accounting_basis' => 'accrual']);
        $book = Book::create(['legal_entity_id' => $entity->getKey(), 'name' => 'Year End PKR', 'code' => 'YEAR9', 'accounting_basis' => 'accrual']);
        $calendarPath = '/api/v1/accounting/accounting-core/books/'.$book->getKey().'/fiscal-calendars';
        $periodPath = '/api/v1/accounting/accounting-periods/periods';
        $periods = [];
        foreach ([2026, 2027] as $year) {
            $dates = ['starts_on' => $year.'-01-01', 'ends_on' => $year.'-12-31'];
            $test->postJson($calendarPath, $dates)->assertCreated();
            $id = $test->postJson($periodPath, $dates + ['book_id' => $book->getKey()])
                ->assertCreated()->assertJsonPath('data.attributes.state', 'open')->json('data.id');
            $periods[$year] = AccountingPeriod::query()->findOrFail($id);
        }
        expect($entity->currency_code)->toBe('PKR')->and($book->fiscalCalendars()->count())->toBe(2);

        $accounts = [];
        foreach ([
            ['cash', '1000', 'asset', 'debit'], ['equipment', '1500', 'asset', 'debit'],
            ['accumulated', '1590', 'asset', 'credit'], ['accrued', '2100', 'liability', 'credit'],
            ['capital', '3000', 'equity', 'credit'], ['revenue', '4000', 'revenue', 'credit'],
            ['expense', '5000', 'expense', 'debit'], ['depreciation', '5300', 'expense', 'debit'],
        ] as [$name, $code, $type, $normal]) {
            $accounts[$name] = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => $code, 'name' => $name,
                'type' => $type, 'normal_balance' => $normal])->getKey();
        }

        $draft = fn (string $number, string $date, string $debit, string $credit, string $amount, array $source = []): JournalEntry => app(CreateJournal::class)->handle($source + ['book_id' => $book->getKey(), 'entry_number' => 'YEAR9-'.$number, 'entry_date' => $date], [
                ['account_id' => $accounts[$debit], 'debit' => $amount], ['account_id' => $accounts[$credit], 'credit' => $amount],
            ]);
        $gl = '/api/v1/accounting/general-ledger';
        $post = function (JournalEntry $entry) use ($gl, $accountant, $test): JournalEntry {
            $test->postJson($gl.'/'.$entry->getKey().'/post')->assertOk();
            $entry->refresh();
            expect($entry->posted_by)->toBe((string) $accountant->getKey())->and($entry->isBalanced())->toBeTrue();

            return $entry;
        };
        $balances = function (string $date) use ($book): array {
            $rows = collect(app(AccountBalances::class)->handle($book->getKey(), $date));
            $total = fn (string $field): string => $rows->reduce(fn (string $sum, array $row): string => bcadd($sum, $row[$field], 2), '0.00');
            expect($total('debits'))->toBe($total('credits'))->and($total('balance'))->toBe('0.00');

            return [$rows->pluck('balance', 'account_id')->all(), $total('debits')];
        };

        $opening = $post($draft('OPEN', '2026-01-01', 'cash', 'capital', '10000.00'));
        expect($balances('2026-01-01'))->toBe([[$accounts['cash'] => '10000.00', $accounts['capital'] => '-10000.00'], '10000.00']);

        $category = app(CreateCategory::class)->handle(['team_id' => $team->getKey(), 'category_ref' => 'YEAR9-EQUIPMENT', 'name' => 'Equipment',
            'asset_account_ref' => (string) $accounts['equipment'], 'depreciation_account_ref' => (string) $accounts['depreciation'],
            'useful_life_months' => 12, 'depreciation_method' => 'straight_line']);
        $asset = app(AcquireAsset::class)->handle($category, ['team_id' => $team->getKey(), 'asset_ref' => 'YEAR9-ASSET', 'name' => 'Synthetic equipment',
            'currency' => 'PKR', 'acquired_on' => '2026-12-01', 'cost' => '1200.12']);
        $booking = $post($draft('ASSET', '2026-12-01', 'equipment', 'cash', '1200.12', ['source_type' => 'fixed_asset', 'source_id' => (string) $asset->getKey()]));
        $capitalizer = app(CapitalizeAsset::class);
        $asset = $capitalizer->handle($asset, (string) $book->getKey());
        expect($asset->status->value)->toBe('capitalized')->and($asset->books()->sole()->book_ref)->toBe((string) $book->getKey())
            ->and($asset->books()->sole()->cost)->toBe('1200.12')->and($booking->source_id)->toBe((string) $asset->getKey());
        expect(fn () => $capitalizer->handle($asset, (string) $book->getKey()))->toThrow(InvalidAsset::class);

        $sale = $post($draft('SALE', '2026-12-15', 'cash', 'revenue', '600.25'));
        $post($draft('EXPENSE', '2026-12-16', 'expense', 'cash', '125.10'));
        $schedule = app(CreateDepreciationSchedule::class)->handle(['team_id' => $team->getKey(), 'asset_ref' => $asset->asset_ref,
            'book_ref' => (string) $book->getKey(), 'method' => 'straight_line', 'useful_life_months' => 12,
            'cost' => $asset->cost, 'residual_value' => $asset->salvage_value, 'start_date' => '2026-12-01', 'currency' => $asset->currency]);
        $runner = app(RunDepreciation::class);
        $run = $runner->handle($schedule, '2026-12-01', '2026-12-31');
        $staleRun = $run->fresh();
        expect($run->amount)->toBe('100.01')->and($run->accumulated_amount)->toBe('100.01')->and($schedule->currency)->toBe('PKR');
        expect(fn () => $runner->handle($schedule, '2026-12-01', '2026-12-31'))->toThrow(InvalidDepreciation::class, 'already exists');
        $depreciation = $post($draft('DEPRECIATION', '2026-12-31', 'depreciation', 'accumulated', $run->amount,
            ['source_type' => 'depreciation_run', 'source_id' => (string) $run->getKey()]));
        $recordRun = app(PostDepreciationRun::class);
        $run = $recordRun->handle($run, $accountant->getKey(), (string) $depreciation->getKey());
        expect(fn () => $recordRun->handle($staleRun, $accountant->getKey(), 'different journal'))->toThrow(InvalidDepreciation::class);
        expect($run->fresh()->journal_ref)->toBe((string) $depreciation->getKey())->and($depreciation->source_id)->toBe((string) $run->getKey())
            ->and($schedule->runs()->count())->toBe(1)->and($run->posted_by)->toBe($accountant->getKey());

        $accrual = $post($draft('ACCRUAL', '2026-12-31', 'expense', 'accrued', '25.05', ['journal_type' => 'accrual']));
        $originalAccrual = $accrual->getRawOriginal();
        $lineEvidence = fn (JournalEntry $entry): array => $entry->lines()->orderBy('id')->get()->map->getRawOriginal()->all();
        $accrualLines = $lineEvidence($accrual);
        $saleLines = $lineEvidence($sale);
        $saleHeader = $sale->getRawOriginal();

        $transition = $periodPath.'/'.$periods[2026]->getKey().'/transition';
        $test->postJson($transition, ['state' => 'soft_closed', 'reason' => 'Initial close'])->assertOk();
        $adjustment = $draft('ADJUST', '2026-12-31', 'expense', 'cash', '5.02', ['journal_type' => 'correction']);
        expect(fn () => app(PostJournal::class)->handle($adjustment, (string) $accountant->getKey()))->toThrow(InvalidPeriodTransition::class, 'closed');
        expect($adjustment->fresh()->status)->toBe(JournalStatus::Draft);
        $beforeReopen = $periods[2026]->fresh()->getRawOriginal();
        $login($viewerToken);
        $test->postJson($transition, ['state' => 'open', 'reason' => 'Unauthorized reopen'])->assertForbidden();
        $login($outsiderToken);
        $test->getJson($periodPath)->assertOk()->assertJsonCount(0, 'data');
        $test->postJson($transition, ['state' => 'open', 'reason' => 'Foreign reopen'])->assertForbidden();
        $login($accountantToken);
        $test->postJson($transition, ['state' => 'open', 'reason' => 'Accountant is not the owner'])->assertForbidden();
        $login($ownerToken);
        $test->postJson($transition, ['state' => 'open'])->assertUnprocessable();
        expect($periods[2026]->fresh()->getRawOriginal())->toBe($beforeReopen);

        $test->travelTo(new DateTimeImmutable('2027-01-01T09:00:00Z'));
        $test->postJson($transition, ['state' => 'open', 'reason' => 'Record omitted synthetic expense'])->assertOk()
            ->assertJsonPath('data.attributes.reopened_by', (string) $owner->getKey())
            ->assertJsonPath('data.attributes.reopen_reason', 'Record omitted synthetic expense');
        $login($accountantToken);
        $post($adjustment);
        $test->postJson($transition, ['state' => 'soft_closed', 'reason' => 'Reconciled after adjustment'])->assertOk();
        expect($sale->fresh()->getRawOriginal())->toBe($saleHeader)->and($lineEvidence($sale))->toBe($saleLines);

        [$closingBalances, $turnover] = $balances('2026-12-31');
        expect($turnover)->toBe('12055.55')->and($closingBalances[$accounts['cash']])->toBe('9270.01')
            ->and($closingBalances[$accounts['equipment']])->toBe('1200.12')
            ->and($closingBalances[$accounts['accumulated']])->toBe('-100.01')
            ->and($closingBalances[$accounts['accrued']])->toBe('-25.05');
        $statements = '/api/v1/accounting/financial-statements';
        $bookQuery = '?book_id='.$book->getKey();
        $test->getJson($statements.'/profit-and-loss'.$bookQuery.'&start_date=2026-01-01&end_date=2026-12-31')->assertOk()
            ->assertJsonPath('data.revenue.total', 600.25)->assertJsonPath('data.expenses.total', 255.18)->assertJsonPath('data.net_income', 345.07);
        $test->getJson($statements.'/balance-sheet'.$bookQuery.'&as_of_date=2026-12-31')->assertOk()
            ->assertJsonPath('data.assets.total', 10370.12)->assertJsonPath('data.liabilities.total', 25.05)
            ->assertJsonPath('data.equity.retained_earnings', 345.07)->assertJsonPath('data.total_liabilities_and_equity', 10370.12)
            ->assertJsonPath('data.balance_check', 0);
        expect($balances('2027-01-01'))->toBe([$closingBalances, $turnover]);
        $test->getJson($statements.'/balance-sheet'.$bookQuery.'&as_of_date=2027-01-01')->assertOk()
            ->assertJsonPath('data.assets.total', 10370.12)->assertJsonPath('data.equity.retained_earnings', 345.07);
        $test->getJson($statements.'/profit-and-loss'.$bookQuery.'&start_date=2027-01-01&end_date=2027-01-01')->assertOk()->assertJsonPath('data.net_income', 0);

        $test->postJson($transition, ['state' => 'hard_closed', 'reason' => 'Finalize synthetic period'])->assertOk();
        $periodUrl = $periodPath.'/'.$periods[2026]->getKey();
        $test->postJson($periodUrl.'/lock')->assertOk()->assertJsonPath('data.attributes.locked_by', (string) $accountant->getKey());
        $locked = $periods[2026]->fresh()->getRawOriginal();
        $test->postJson($periodUrl.'/lock')->assertOk();
        $test->postJson($transition, ['state' => 'open', 'reason' => 'Hard closed'])->assertUnprocessable();
        expect($periods[2026]->fresh()->getRawOriginal())->toBe($locked);
        $periodEvidence = $periods[2026]->fresh()->evidence;
        expect(array_column($periodEvidence, 'to'))->toBe(['soft_closed', 'open', 'soft_closed', 'hard_closed'])
            ->and($periodEvidence[1])->toMatchArray(['actor' => (string) $owner->getKey(),
                'reason' => 'Record omitted synthetic expense', 'at' => '2027-01-01T09:00:00+00:00']);

        $test->travelTo(new DateTimeImmutable('2027-01-02T09:00:00Z'));
        $reverse = app(ReverseJournal::class);
        $reversal = $reverse->handle($accrual, ['entry_date' => '2027-01-02'], (string) $accountant->getKey());
        expect(fn () => $reverse->handle($accrual, ['entry_date' => '2027-01-02']))->toThrow(InvalidJournal::class);
        expect($reversal->reversal_of_id)->toBe($accrual->getKey())->and($reversal->entry_date->toDateString())->toBe('2027-01-02')
            ->and($reversal->totalDebits())->toBe('25.05')->and($reversal->totalCredits())->toBe('25.05')
            ->and($lineEvidence($accrual))->toBe($accrualLines)
            ->and($accrual->fresh()->getRawOriginal('posted_at'))->toBe($originalAccrual['posted_at']);
        $post($draft('NEXT-SALE', '2027-01-03', 'cash', 'revenue', '80.13'));
        [$next, $nextTurnover] = $balances('2027-01-03');
        expect($nextTurnover)->toBe('12160.73')->and($next[$accounts['cash']])->toBe('9350.14')->and($next[$accounts['accrued']])->toBe('0.00')
            ->and($balances('2026-12-31'))->toBe([$closingBalances, $turnover]);
        $test->getJson($statements.'/profit-and-loss'.$bookQuery.'&start_date=2027-01-01&end_date=2027-01-03')->assertOk()->assertJsonPath('data.net_income', 105.18);
        $test->getJson($statements.'/balance-sheet'.$bookQuery.'&as_of_date=2027-01-03')->assertOk()
            ->assertJsonPath('data.assets.total', 10450.25)->assertJsonPath('data.equity.retained_earnings', 450.25)->assertJsonPath('data.balance_check', 0);

        $evidence = [
            'book_id' => $book->getKey(), 'period_id' => $periods[2026]->getKey(), 'opening_journal_id' => $opening->getKey(),
            'asset_id' => $asset->getKey(), 'asset_journal_id' => $booking->getKey(), 'depreciation_run_id' => $run->getKey(),
            'depreciation_journal_id' => $depreciation->getKey(), 'accrual_journal_id' => $accrual->getKey(), 'reversal_journal_id' => $reversal->getKey(),
            'reported_retained_earnings' => '345.07', 'currency' => 'PKR',
        ];
        $yearEnd = '/api/v1/accounting/year-end';
        $close = YearEndPeriod::query()->findOrFail($test->postJson($yearEnd, ['period_ref' => 'YEAR9-FY2026', 'period_end' => '2026-12-31',
            'opening_balances' => $closingBalances, 'evidence' => $evidence])->assertCreated()->json('data.id'));
        $add = app(AddYearEndAdjustment::class);
        $yearEndAdjustment = ['adjustment_ref' => 'YEAR9-ACCRUAL', 'description' => 'Linked posted accrual',
            'amount' => '-25.05', 'journal_ref' => (string) $accrual->getKey()];
        $test->postJson($yearEnd.'/'.$close->getKey().'/adjustments', $yearEndAdjustment)->assertCreated();
        $staleClose = $close->fresh();
        $test->postJson($yearEnd.'/'.$close->getKey().'/lock')->assertOk();
        expect(fn () => $add->handle($staleClose, array_replace($yearEndAdjustment, ['adjustment_ref' => 'LATE'])))->toThrow(InvalidYearEnd::class);
        expect(fn () => app(LockYearEnd::class)->handle($staleClose, $accountant->getKey()))->toThrow(InvalidYearEnd::class);
        expect($close->fresh()->evidence)->toBe($evidence)->and($close->fresh()->locked_by)->toBe($accountant->getKey())
            ->and($close->adjustments()->sole()->journal_ref)->toBe((string) $accrual->getKey())
            ->and($close->fresh()->opening_balances)->toBe($closingBalances)
            ->and($close->fresh()->retained_earnings)->toBe('-25.05000000');

        $audit = '/api/v1/accounting/audit-support';
        $auditId = $test->postJson($audit, ['reference' => 'YEAR9-AUDIT', 'title' => 'Synthetic year-end evidence',
            'owner_id' => $accountant->getKey(), 'evidence' => $evidence + ['year_end_period_id' => $close->getKey()]])
            ->assertCreated()->json('data.id');
        $staleAudit = AuditRequest::query()->findOrFail($auditId);
        $test->postJson($audit.'/'.$auditId.'/submit')->assertOk()->assertJsonPath('data.attributes.status', 'submitted');
        $auditRequest = $staleAudit->fresh();
        expect($auditRequest->evidence)->toMatchArray($evidence)->and($auditRequest->submitted_at->toIso8601String())->toBe('2027-01-02T09:00:00+00:00');
        expect(fn () => app(SubmitAuditRequest::class)->handle($staleAudit))->toThrow(InvalidArgumentException::class);
        expect($auditRequest->fresh()->getRawOriginal())->toBe($auditRequest->getRawOriginal());
        $login($viewerToken);
        $test->postJson($audit.'/'.$auditId.'/submit')->assertForbidden();
        $test->postJson($yearEnd.'/'.$close->getKey().'/archive')->assertForbidden();
        expect(JournalEntry::query()->where('book_id', $book->getKey())->count())->toBe(9)
            ->and($close->fresh()->status->value)->toBe('locked');
        Http::assertNothingSent();
    }
}

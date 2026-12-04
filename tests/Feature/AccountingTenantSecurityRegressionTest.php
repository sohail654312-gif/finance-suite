<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\Sanctum;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\Core\Support\TenantOwnership;
use Liberu\Accounting\FinancialStatements\Exceptions\InvalidStatementRequest;
use Liberu\Accounting\FinancialStatements\Queries\StatementQuery;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Actions\PostJournal;
use Liberu\Accounting\GeneralLedger\Actions\ReverseJournal;
use Liberu\Accounting\GeneralLedger\Enums\JournalStatus;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;

function securityLedgerFixture(int $teamId, string $amount): array
{
    $entity = LegalEntity::create(['team_id' => $teamId, 'name' => 'Synthetic security company', 'currency_code' => 'GBP']);
    $book = Book::create(['legal_entity_id' => $entity->id, 'name' => 'Synthetic security book', 'code' => 'SEC-'.$teamId]);
    $cash = Account::create(['legal_entity_id' => $entity->id, 'code' => '1000', 'name' => 'Synthetic cash', 'type' => 'asset', 'normal_balance' => 'debit', 'metadata' => ['is_cash_equivalent' => true]]);
    $revenue = Account::create(['legal_entity_id' => $entity->id, 'code' => '4000', 'name' => 'Synthetic revenue', 'type' => 'revenue', 'normal_balance' => 'credit']);
    $lines = [['account_id' => $cash->id, 'debit' => $amount], ['account_id' => $revenue->id, 'credit' => $amount]];
    $journal = app(PostJournal::class)->handle(app(CreateJournal::class)->handle(['book_id' => $book->id, 'entry_date' => '2026-10-14'], $lines));

    return compact('entity', 'book', 'cash', 'revenue', 'lines', 'journal');
}

beforeEach(function (): void {
    config(['accounting-periods.setup_mode' => true]);
    $this->securityOwner = User::factory()->create();
    $this->securityTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->securityOwner);
    $this->securityOwner->refresh();
    $this->securityStranger = User::factory()->create();
    $this->securityOtherTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->securityStranger);
    $this->securityStranger->refresh();
    $this->securityLedger = securityLedgerFixture($this->securityTeam->id, '100.00');
    $this->securityOtherLedger = securityLedgerFixture($this->securityOtherTeam->id, '900.00');
});

it('returns owned statements and rejects foreign books on every statement API', function (string $endpoint): void {
    $parameters = ['book_id' => $this->securityLedger['book']->id, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'as_of_date' => '2026-10-31', 'comparative_start_date' => '2025-10-01', 'comparative_end_date' => '2025-10-31', 'account_id' => $this->securityLedger['cash']->id];
    Sanctum::actingAs($this->securityOwner->fresh(), ['accounting.financial-statements.read']);
    $this->getJson('/api/v1/accounting/financial-statements/'.$endpoint.'?'.http_build_query($parameters))->assertOk();
    $parameters['book_id'] = $this->securityOtherLedger['book']->id;
    $parameters['account_id'] = $this->securityOtherLedger['cash']->id;
    $this->getJson('/api/v1/accounting/financial-statements/'.$endpoint.'?'.http_build_query($parameters))->assertNotFound();
})->with(['profit-and-loss', 'balance-sheet', 'cash-flow', 'changes-in-equity', 'comparative', 'drill-through']);

it('preserves actual financial balances and original posting history for the authorized owner', function (): void {
    Sanctum::actingAs($this->securityOwner->fresh(), ['accounting.financial-statements.read']);
    $this->getJson('/api/v1/accounting/financial-statements/profit-and-loss?'.http_build_query(['book_id' => $this->securityLedger['book']->id, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']))
        ->assertOk()->assertJsonPath('data.net_income', 100);
    $query = app(StatementQuery::class);
    $sheet = $query->balanceSheet($this->securityLedger['book']->id, '2026-10-31');
    $cash = $query->cashFlow($this->securityLedger['book']->id, '2026-10-01', '2026-10-31');
    expect($sheet['assets']['total'])->toEqual(100)->and($sheet['total_liabilities_and_equity'])->toEqual(100)
        ->and($sheet['balance_check'])->toEqual(0)->and($cash['ending_cash'])->toEqual(100)
        ->and($cash['classification_complete'])->toBeFalse()
        ->and($this->securityLedger['journal']->totalDebits())->toBe('100.00')
        ->and($this->securityLedger['journal']->totalCredits())->toBe('100.00');
});

it('rejects direct cross-company statement queries instead of relying only on controller policies', function (string $method): void {
    $this->actingAs($this->securityOwner->fresh());
    $query = app(StatementQuery::class);
    $id = $this->securityOtherLedger['book']->id;
    $action = match ($method) {
        'balanceSheet' => fn () => $query->balanceSheet($id, '2026-10-31'),
        'comparative' => fn () => $query->comparative($id, '2026-10-01', '2026-10-31', '2025-10-01', '2025-10-31'),
        'drillThrough' => fn () => $query->drillThrough($id, $this->securityOtherLedger['cash']->id, '2026-10-01', '2026-10-31'),
        default => fn () => $query->{$method}($id, '2026-10-01', '2026-10-31'),
    };
    expect($action)->toThrow(InvalidStatementRequest::class, 'not accessible');
})->with(['profitAndLoss', 'balanceSheet', 'cashFlow', 'changesInEquity', 'comparative', 'drillThrough']);

it('rejects missing capabilities and users without a selected company', function (bool $owned): void {
    $user = $owned ? $this->securityOwner->fresh() : User::factory()->create();
    Sanctum::actingAs($user, $owned ? [] : ['accounting.financial-statements.read']);
    $this->getJson('/api/v1/accounting/financial-statements/profit-and-loss?'.http_build_query(['book_id' => $this->securityLedger['book']->id, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']))->assertForbidden();
})->with([true, false]);

it('rejects forged selectors and stale cached team relationships', function (bool $persisted): void {
    $owner = $this->securityOwner->fresh()->load('currentTeam', 'teams');
    $owner->forceFill(['current_team_id' => $this->securityOtherTeam->id]);
    if ($persisted) {
        $owner->save();
    }
    expect(TenantOwnership::currentTeamId($owner))->toBeNull()
        ->and(TenantOwnership::owns($owner, $this->securityOtherTeam->id))->toBeFalse();
})->with([false, true]);

it('rechecks revoked membership even when the user has cached its teams', function (): void {
    $member = User::factory()->create(['current_team_id' => $this->securityTeam->id]);
    $this->securityTeam->users()->attach($member->id, ['role' => 'editor']);
    $member->load('currentTeam', 'teams');
    expect(TenantOwnership::currentTeamId($member))->toBe($this->securityTeam->id);
    $this->securityTeam->users()->detach($member->id);
    expect(TenantOwnership::currentTeamId($member))->toBeNull();
});

it('requires a persisted supported actor and canonical team identifiers', function (): void {
    $owner = $this->securityOwner->fresh();
    expect(TenantOwnership::currentTeamId(null))->toBeNull()
        ->and(TenantOwnership::currentTeamId(Mockery::mock(Authenticatable::class)))->toBeNull()
        ->and(TenantOwnership::currentTeamId(User::factory()->make(['current_team_id' => $this->securityTeam->id])))->toBeNull()
        ->and(TenantOwnership::owns($owner, (string) $this->securityTeam->id))->toBeTrue()
        ->and(TenantOwnership::owns($owner, $this->securityTeam->id.'.0'))->toBeFalse()
        ->and(TenantOwnership::owns($owner, '1e0'))->toBeFalse()
        ->and(TenantOwnership::owns($owner, (string) PHP_INT_MAX.'0'))->toBeFalse()
        ->and(TenantOwnership::owns($owner, null))->toBeFalse();
});

it('blocks direct foreign posting and reversal without changing financial history', function (string $operation): void {
    $fixture = $this->securityOtherLedger;
    $journal = $operation === 'post' ? app(CreateJournal::class)->handle(['book_id' => $fixture['book']->id, 'entry_date' => '2026-10-14'], $fixture['lines']) : $fixture['journal'];
    $before = JournalEntry::count();
    $status = $journal->status;
    $this->actingAs($this->securityOwner->fresh());
    expect(fn () => $operation === 'post' ? app(PostJournal::class)->handle($journal, (string) $this->securityOwner->id) : app(ReverseJournal::class)->handle($journal, ['entry_date' => '2026-10-15'], (string) $this->securityOwner->id))
        ->toThrow(AuthorizationException::class);
    expect(JournalEntry::count())->toBe($before)->and($journal->fresh()->status)->toBe($status)
        ->and($fixture['journal']->totalDebits())->toBe('900.00')->and($fixture['journal']->totalCredits())->toBe('900.00');
})->with(['post', 'reverse']);

it('rejects a spoofed posting actor and an unauthorized member even with a write token', function (bool $spoofed): void {
    $fixture = $this->securityLedger;
    $journal = app(CreateJournal::class)->handle(['book_id' => $fixture['book']->id, 'entry_date' => '2026-10-14'], $fixture['lines']);
    if ($spoofed) {
        $actor = $this->securityOwner->fresh();
        $actorRef = (string) $this->securityStranger->id;
    } else {
        $actor = User::factory()->create(['current_team_id' => $this->securityTeam->id]);
        $this->securityTeam->users()->attach($actor->id, ['role' => 'editor']);
        $actorRef = (string) $actor->id;
    }
    Sanctum::actingAs($actor, ['accounting.general-ledger.write']);
    expect(fn () => app(PostJournal::class)->handle($journal, $actorRef))->toThrow(AuthorizationException::class);
    expect($journal->fresh()->status)->toBe(JournalStatus::Draft);
})->with([true, false]);

it('posts and reverses through the permitted owner boundary with exact opposing effects', function (): void {
    $fixture = $this->securityLedger;
    $journal = app(CreateJournal::class)->handle(['book_id' => $fixture['book']->id, 'entry_date' => '2026-10-14'], $fixture['lines']);
    $this->actingAs($this->securityOwner->fresh());
    $posted = app(PostJournal::class)->handle($journal, (string) $this->securityOwner->id);
    $reversed = app(ReverseJournal::class)->handle($posted, ['entry_date' => '2026-10-15'], (string) $this->securityOwner->id);
    expect($posted->fresh()->status)->toBe(JournalStatus::Reversed)->and($reversed->totalDebits())->toBe('100.00')->and($reversed->totalCredits())->toBe('100.00');
    $query = app(StatementQuery::class);
    expect($query->profitAndLoss($fixture['book']->id, '2026-10-14', '2026-10-14')['net_income'])->toEqual(200)
        ->and($query->profitAndLoss($fixture['book']->id, '2026-10-14', '2026-10-15')['net_income'])->toEqual(100);
});

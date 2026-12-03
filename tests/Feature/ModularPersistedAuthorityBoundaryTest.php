<?php

declare(strict_types=1);

use App\Models\Team;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\Core\Support\TenantOwnership;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->modularAuthorityTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->modularAuthorityOwner = $owner->fresh();
    Sanctum::actingAs($this->modularAuthorityOwner, ['*']);
    $this->modularAuthorityEntity = $this->postJson('/api/v1/accounting/accounting-core/legal-entities', [
        'name' => 'Persisted authority entity', 'currency_code' => 'USD', 'accounting_basis' => 'accrual',
    ])->assertCreated()->json('data.id');
    $this->modularAuthorityBook = $this->postJson('/api/v1/accounting/accounting-core/books', [
        'legal_entity_id' => $this->modularAuthorityEntity, 'name' => 'Authorized book', 'code' => 'AUTH', 'accounting_basis' => 'accrual',
    ])->assertCreated()->json('data.id');
    $ids = [];
    foreach ([['1000', 'Cash', 'asset'], ['4000', 'Revenue', 'revenue']] as [$code, $name, $type]) {
        $ids[] = $this->postJson('/api/v1/accounting/chart-of-accounts/accounts', ['legal_entity_id' => $this->modularAuthorityEntity,
            'code' => $code, 'name' => $name, 'type' => $type])->assertCreated()->json('data.id');
    }
    $this->modularAuthorityPayload = ['book_id' => $this->modularAuthorityBook, 'entry_date' => '2026-06-01', 'lines' => [
        ['account_id' => $ids[0], 'debit' => '1.00', 'credit' => '0.00'],
        ['account_id' => $ids[1], 'debit' => '0.00', 'credit' => '1.00'],
    ]];
    $this->modularAuthorityJournal = $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertCreated()->json('data.id');
});

it('does not turn a full scope token into accounting write authority for a viewer', function (): void {
    $viewer = User::factory()->create(['current_team_id' => $this->modularAuthorityTeam->getKey()]);
    $this->modularAuthorityTeam->users()->attach($viewer, ['role' => 'viewer']);
    Sanctum::actingAs($viewer, ['*']);
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities')->assertSuccessful()->assertJsonCount(1, 'data');
    $this->postJson('/api/v1/accounting/accounting-core/legal-entities', ['name' => 'Forbidden entity', 'currency_code' => 'USD'])->assertForbidden();
    $this->patchJson('/api/v1/accounting/accounting-core/legal-entities/'.$this->modularAuthorityEntity, ['name' => 'Unauthorized rename'])->assertForbidden();
    $this->postJson('/api/v1/accounting/accounting-core/books', ['legal_entity_id' => $this->modularAuthorityEntity,
        'name' => 'Forbidden book', 'code' => 'BAD', 'accounting_basis' => 'accrual'])->assertForbidden();
    $this->postJson('/api/v1/accounting/chart-of-accounts/accounts', ['legal_entity_id' => $this->modularAuthorityEntity,
        'code' => '9000', 'name' => 'Forbidden account', 'type' => 'asset'])->assertForbidden();
    $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertForbidden();
    $this->postJson('/api/v1/accounting/general-ledger/'.$this->modularAuthorityJournal.'/post')->assertForbidden();
    $this->deleteJson('/api/v1/accounting/general-ledger/'.$this->modularAuthorityJournal)->assertForbidden();
    expect(LegalEntity::sole()->name)->toBe('Persisted authority entity')->and(JournalEntry::count())->toBe(1)
        ->and(JournalEntry::sole()->posted_at)->toBeNull();
});

it('allows a current accounting role to author owned modular records', function (string $role): void {
    $member = User::factory()->create(['current_team_id' => $this->modularAuthorityTeam->getKey()]);
    $this->modularAuthorityTeam->users()->attach($member, ['role' => $role]);
    Sanctum::actingAs($member, ['*']);
    expect(TenantOwnership::currentTeamId($member, write: true))->toBe($this->modularAuthorityTeam->getKey());
    $this->patchJson('/api/v1/accounting/accounting-core/legal-entities/'.$this->modularAuthorityEntity, ['name' => 'Reviewed entity'])->assertSuccessful();
    $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertCreated();
    expect(LegalEntity::sole()->name)->toBe('Reviewed entity')->and(JournalEntry::count())->toBe(2);
})->with(['admin', 'accountant']);

it('ignores cached membership and selected team when the persisted selection points to a foreign team', function (): void {
    $actor = $this->modularAuthorityOwner;
    $actor->load('currentTeam', 'teams', 'ownedTeams');
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    DB::table('users')->where('id', $actor->getKey())->update(['current_team_id' => $other->getKey()]);
    expect(TenantOwnership::currentTeamId($actor))->toBeNull();
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities')->assertForbidden();
    $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertForbidden();
    expect(JournalEntry::count())->toBe(1);
});

it('uses a newly selected owned team and denies the former team despite cached relations', function (): void {
    $actor = $this->modularAuthorityOwner;
    $actor->load('currentTeam', 'ownedTeams');
    $second = Team::forceCreate(['user_id' => $actor->getKey(), 'name' => 'Second owned team', 'personal_team' => false]);
    DB::table('users')->where('id', $actor->getKey())->update(['current_team_id' => $second->getKey()]);
    expect(TenantOwnership::currentTeamId($actor))->toBe($second->getKey());
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities')->assertSuccessful()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities/'.$this->modularAuthorityEntity)->assertForbidden();
    $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertNotFound();
});

it('rechecks membership and role revocation against persisted modular authority', function (): void {
    $member = User::factory()->create(['current_team_id' => $this->modularAuthorityTeam->getKey()]);
    $this->modularAuthorityTeam->users()->attach($member, ['role' => 'accountant']);
    Sanctum::actingAs($member, ['*']);
    $member->load('currentTeam', 'teams');
    expect(TenantOwnership::currentTeamId($member, write: true))->toBe($this->modularAuthorityTeam->getKey());
    $this->modularAuthorityTeam->users()->updateExistingPivot($member, ['role' => 'viewer']);
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities')->assertSuccessful();
    $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertForbidden();
    $this->modularAuthorityTeam->users()->detach($member);
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities')->assertForbidden();
    expect(TenantOwnership::currentTeamId($member))->toBeNull()->and(JournalEntry::count())->toBe(1);
});

it('still requires a write token ability from a team owner', function (): void {
    Sanctum::actingAs($this->modularAuthorityOwner, ['accounting.core.read', 'accounting.general-ledger.read']);
    $this->getJson('/api/v1/accounting/accounting-core/legal-entities')->assertSuccessful();
    $this->postJson('/api/v1/accounting/general-ledger', $this->modularAuthorityPayload)->assertForbidden();
    expect(TenantOwnership::currentTeamId(null))->toBeNull();
});

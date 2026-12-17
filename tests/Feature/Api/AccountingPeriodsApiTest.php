<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\Periods\Models\AccountingPeriod;

uses(RefreshDatabase::class);

it('requires the accounting periods read ability', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['accounting.core.read']);
    $this->getJson('/api/v1/accounting/accounting-periods/periods')->assertForbidden();
});

it('creates, transitions, locks, and checks posting dates', function (): void {
    $user = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($user);
    Sanctum::actingAs($user->fresh(), ['accounting.periods.read', 'accounting.periods.write']);
    $entity = LegalEntity::query()->create([
        'team_id' => $team->getKey(), 'name' => 'Periods Entity', 'currency_code' => 'GBP', 'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->id, 'name' => 'Periods Book', 'code' => 'PER',
        'accounting_basis' => 'accrual', 'is_active' => true,
    ]);

    $period = $this->postJson('/api/v1/accounting/accounting-periods/periods', [
        'book_id' => $book->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31',
    ])->assertCreated()->assertJsonPath('data.attributes.state', 'open')->json('data');

    $periodId = $period['id'];
    $this->getJson("/api/v1/accounting/accounting-periods/periods/{$periodId}/posting-allowed?date=2026-01-15")
        ->assertOk()->assertJsonPath('data.allowed', true);
    $this->postJson("/api/v1/accounting/accounting-periods/periods/{$periodId}/transition", ['state' => 'soft_closed'])
        ->assertOk()->assertJsonPath('data.attributes.state', 'soft_closed');
    $this->postJson("/api/v1/accounting/accounting-periods/periods/{$periodId}/transition", ['state' => 'hard_closed'])
        ->assertOk()->assertJsonPath('data.attributes.state', 'hard_closed');
    $this->postJson("/api/v1/accounting/accounting-periods/periods/{$periodId}/lock")
        ->assertOk()->assertJsonPath('data.attributes.locked_by', (string) $user->id);
    $this->getJson("/api/v1/accounting/accounting-periods/periods/{$periodId}/posting-allowed?date=2026-01-15")
        ->assertOk()->assertJsonPath('data.allowed', false);
});

it('rejects overlapping periods and requires a reason to reopen', function (): void {
    $user = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($user);
    Sanctum::actingAs($user->fresh(), ['accounting.periods.write']);
    $entity = LegalEntity::query()->create([
        'team_id' => $team->getKey(), 'name' => 'Overlap Entity', 'currency_code' => 'GBP', 'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->id, 'name' => 'Overlap Book', 'code' => 'OVR',
        'accounting_basis' => 'accrual', 'is_active' => true,
    ]);
    $period = AccountingPeriod::query()->create(['book_id' => $book->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31', 'state' => 'open']);
    $this->postJson('/api/v1/accounting/accounting-periods/periods', ['book_id' => $book->id, 'starts_on' => '2026-01-15', 'ends_on' => '2026-02-15'])->assertUnprocessable();
    $this->postJson("/api/v1/accounting/accounting-periods/periods/{$period->id}/transition", ['state' => 'soft_closed'])->assertOk();
    $this->postJson("/api/v1/accounting/accounting-periods/periods/{$period->id}/transition", ['state' => 'open'])->assertUnprocessable();
    $this->postJson("/api/v1/accounting/accounting-periods/periods/{$period->id}/transition", ['state' => 'open', 'reason' => 'Correction approved'])->assertOk();
});

it('requires the selected workspace owner and preserves written evidence when a soft-closed month reopens', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $entity = LegalEntity::query()->create([
        'team_id' => $team->getKey(), 'name' => 'Control Pilot', 'currency_code' => 'GBP', 'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->getKey(), 'name' => 'Control Book', 'code' => 'CTRL',
        'accounting_basis' => 'accrual', 'is_active' => true,
    ]);
    $period = AccountingPeriod::query()->create([
        'book_id' => $book->getKey(), 'starts_on' => '2026-05-01', 'ends_on' => '2026-05-31', 'state' => 'soft_closed',
    ]);
    $url = '/api/v1/accounting/accounting-periods/periods/'.$period->getKey();
    $before = $period->fresh()->getRawOriginal();
    $otherOwner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($otherOwner);
    Sanctum::actingAs($otherOwner->fresh(), ['accounting.periods.write']);
    $this->postJson($url.'/transition', ['state' => 'open', 'reason' => 'Other workspace'])->assertForbidden();
    foreach (['admin', 'accountant'] as $role) {
        $member = User::factory()->create(['current_team_id' => $team->getKey()]);
        $team->users()->attach($member, ['role' => $role]);
        Sanctum::actingAs($member, ['accounting.periods.write']);
        $this->postJson($url.'/transition', ['state' => 'open', 'reason' => 'Attempt to reopen', 'actor' => $owner->getKey()])->assertForbidden();
        expect($period->fresh()->getRawOriginal())->toBe($before);
    }

    Sanctum::actingAs($owner->fresh(), ['accounting.periods.read', 'accounting.periods.write']);
    $this->postJson($url.'/transition', ['state' => 'open', 'reason' => '   '])->assertUnprocessable();
    $this->getJson($url.'/posting-allowed?date=2026-05-15')->assertOk()->assertJsonPath('data.allowed', false);
    $this->postJson($url.'/transition', ['state' => 'open', 'reason' => '  Approved correction  ', 'actor' => $otherOwner->getKey()])
        ->assertOk()->assertJsonPath('data.attributes.reopened_by', (string) $owner->getKey())
        ->assertJsonPath('data.attributes.reopen_reason', 'Approved correction')
        ->assertJsonPath('data.attributes.evidence.0.actor', (string) $owner->getKey())
        ->assertJsonPath('data.attributes.evidence.0.from', 'soft_closed')
        ->assertJsonPath('data.attributes.evidence.0.to', 'open');
    $this->getJson($url.'/posting-allowed?date=2026-05-15')->assertOk()->assertJsonPath('data.allowed', true);
    $this->deleteJson($url)->assertConflict();
    expect($period->fresh()->evidence[0]['at'])->not->toBeEmpty();
});

it('keeps hard-closed months closed after a separately audited owner unlock', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $entity = LegalEntity::query()->create([
        'team_id' => $team->getKey(), 'name' => 'Lock Pilot', 'currency_code' => 'GBP', 'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->getKey(), 'name' => 'Lock Book', 'code' => 'LOCK',
        'accounting_basis' => 'accrual', 'is_active' => true,
    ]);
    $period = AccountingPeriod::query()->create([
        'book_id' => $book->getKey(), 'starts_on' => '2026-06-01', 'ends_on' => '2026-06-30',
        'state' => 'hard_closed', 'locked_at' => now(), 'locked_by' => (string) $owner->getKey(),
    ]);
    $url = '/api/v1/accounting/accounting-periods/periods/'.$period->getKey();
    $admin = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($admin, ['role' => 'admin']);
    Sanctum::actingAs($admin, ['accounting.periods.write']);
    $this->postJson($url.'/unlock', ['reason' => 'Should be refused'])->assertForbidden();

    Sanctum::actingAs($owner->fresh(), ['accounting.periods.read', 'accounting.periods.write']);
    $this->postJson($url.'/unlock', ['reason' => '   '])->assertUnprocessable();
    expect($period->fresh()->locked_at)->not->toBeNull();
    $this->postJson($url.'/unlock', ['reason' => 'Evidence inspection'])
        ->assertOk()->assertJsonPath('data.attributes.locked_at', null)
        ->assertJsonPath('data.attributes.evidence.0.action', 'unlock')
        ->assertJsonPath('data.attributes.evidence.0.actor', (string) $owner->getKey())
        ->assertJsonPath('data.attributes.evidence.0.reason', 'Evidence inspection');
    $this->postJson($url.'/transition', ['state' => 'open', 'reason' => 'Should remain terminal'])->assertUnprocessable();
    $this->getJson($url.'/posting-allowed?date=2026-06-15')->assertOk()->assertJsonPath('data.allowed', false);
});

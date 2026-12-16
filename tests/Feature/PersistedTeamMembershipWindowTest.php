<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\GeneralLedgerService;
use App\Services\TeamManagementService;
use App\Support\PersistedTeamAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-15T09:00:00Z'));
    $this->workspace = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $this->member = User::factory()->create(['current_team_id' => $this->workspace->id]);
    $this->workspace->users()->attach($this->member, ['role' => 'accountant']);
    $this->actingAs($this->member->fresh());
});

it('counts only current active accounting membership for selected and explicit workspace access', function (string $state): void {
    $id = (int) $this->workspace->id;
    $service = app(GeneralLedgerService::class);
    expect(PersistedTeamAccess::selectedTeamId())->toBe($id)
        ->and(PersistedTeamAccess::authorizedTeamIds(write: true))->toBe([$id])
        ->and($service->getWorkspaceKeyMetrics($id))->toBe(['state' => 'empty']);

    $changed = match ($state) {
        'not active' => ['status' => 'inactive'],
        'future grant' => ['effective_from' => now()->addMinute()],
        'ended now' => ['effective_until' => now()],
    };
    DB::table('team_user')->where('team_id', $id)->where('user_id', $this->member->id)->update($changed);

    expect(PersistedTeamAccess::selectedTeamId())->toBeNull()
        ->and(PersistedTeamAccess::selectedTeamId(write: true))->toBeNull()
        ->and(PersistedTeamAccess::authorizedTeamIds())->toBe([])
        ->and($service->getWorkspaceKeyMetrics($id))->toBeNull();
})->with(['not active', 'future grant', 'ended now']);

it('supports active viewer and owner roles without letting inactive workspaces expose reports', function (): void {
    $id = (int) $this->workspace->id;
    DB::table('team_user')->where('team_id', $id)->where('user_id', $this->member->id)
        ->update(['role' => 'viewer', 'effective_from' => now(), 'effective_until' => now()->addMinute()]);
    expect(PersistedTeamAccess::selectedTeamId())->toBe($id)
        ->and(PersistedTeamAccess::selectedTeamId(write: true))->toBeNull()
        ->and(PersistedTeamAccess::authorizedTeamIds())->toBe([$id]);

    $this->actingAs(User::findOrFail($this->workspace->user_id));
    expect(PersistedTeamAccess::selectedTeamId(write: true))->toBe($id);
    $this->workspace->forceFill(['status' => 'inactive'])->save();
    expect(PersistedTeamAccess::selectedTeamId())->toBeNull()
        ->and(PersistedTeamAccess::authorizedTeamIds())->toBe([])
        ->and(app(GeneralLedgerService::class)->getWorkspaceKeyMetrics($id))->toBeNull();
});

it('clears workspace visibility when the signed-in accounting session ends', function (): void {
    $id = (int) $this->workspace->getKey();
    expect(PersistedTeamAccess::authorizedTeamIds())->toBe([$id])
        ->and(PersistedTeamAccess::canReadTeam($id))->toBeTrue();
    Auth::guard('web')->logout();

    expect(PersistedTeamAccess::authorizedTeamIds())->toBe([])
        ->and(PersistedTeamAccess::authorizedTeamIds(write: true))->toBe([])
        ->and(PersistedTeamAccess::selectedTeamId())->toBeNull()
        ->and(PersistedTeamAccess::canReadTeam($id))->toBeFalse();
});

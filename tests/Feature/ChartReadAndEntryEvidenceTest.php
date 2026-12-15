<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->chartOwner = User::factory()->create();
    $this->chartTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->chartOwner);
    $this->actingAs($this->chartOwner->fresh());
});

it('rolls up a same company account group without turning display totals into a ledger entry', function (): void {
    $attributes = ['team_id' => $this->chartTeam->id, 'account_type' => 'asset', 'normal_balance' => 'debit',
        'is_active' => true, 'allow_manual_entry' => true];
    $parent = Account::factory()->create($attributes + ['balance' => '12.50']);
    $group = Account::factory()->create($attributes + ['parent_id' => $parent->id, 'balance' => '7.25']);
    $leaf = Account::factory()->create($attributes + ['parent_id' => $group->id, 'balance' => '10.75']);
    expect((float) $parent->calculated_balance)->toBe(30.50)
        ->and((float) $group->calculated_balance)->toBe(18.00)
        ->and($parent->canAcceptEntries())->toBeFalse()
        ->and($group->canAcceptEntries())->toBeFalse()
        ->and($leaf->canAcceptEntries())->toBeTrue()
        ->and($parent->fresh()->balance)->toBe('12.50')
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps a read-only chart member from creating an unassigned account', function (): void {
    $viewer = User::factory()->create(['current_team_id' => $this->chartTeam->id]);
    $this->chartTeam->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());
    $count = Account::count();
    $draft = Account::factory()->make(['team_id' => null]);
    expect(fn () => $draft->save())->toThrow(DomainException::class, 'current accounting team role')
        ->and(Account::count())->toBe($count)
        ->and($draft->exists)->toBeFalse();
    Http::assertNothingSent();
});

it('does not offer manual chart entry when a leaf is reporting-only or inactive', function (): void {
    $reporting = Account::factory()->create(['team_id' => $this->chartTeam->id, 'allow_manual_entry' => false, 'is_active' => true]);
    $inactive = Account::factory()->create(['team_id' => $this->chartTeam->id, 'allow_manual_entry' => true, 'is_active' => false]);
    expect($reporting->canAcceptEntries())->toBeFalse()
        ->and($inactive->canAcceptEntries())->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);
});

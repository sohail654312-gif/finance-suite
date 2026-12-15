<?php

declare(strict_types=1);

use App\Filament\App\Pages\ConsolidatedReports;
use App\Filament\App\Resources\ConsolidationGroups\ConsolidationGroupResource;
use App\Filament\App\Resources\ConsolidationGroups\Pages\CreateConsolidationGroup;
use App\Filament\App\Resources\ConsolidationGroups\Pages\EditConsolidationGroup;
use App\Models\Account;
use App\Models\ConsolidationGroup;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->consolidationTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->consolidationOwner = $owner->fresh();
    $otherOwner = User::factory()->create();
    $this->consolidationOther = app(TeamManagementService::class)->createPersonalTeamForUser($otherOwner);
    $this->actingAs($this->consolidationOwner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
});

it('does not grant foreign book access merely because a group contains one owned team', function (): void {
    $group = ConsolidationGroup::create(['name' => 'Mixed access', 'owner_team_id' => $this->consolidationTeam->getKey()]);
    $group->members()->sync([$this->consolidationTeam->getKey(), $this->consolidationOther->getKey()]);
    expect((new ConsolidatedReports())->visibleGroups())->not->toHaveKey($group->getKey());
    Livewire::test(ConsolidatedReports::class)->set('data', ['consolidation_group_id' => $group->getKey(), 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])
        ->call('generate')->assertSet('profitAndLoss', null)->assertSet('balanceSheet', null)->assertSet('cashFlow', null);
});

it('rechecks every member permission instead of trusting cached team relationships', function (): void {
    $this->consolidationOther->users()->attach($this->consolidationOwner, ['role' => 'viewer']);
    $group = ConsolidationGroup::create(['name' => 'Independent access', 'owner_team_id' => $this->consolidationTeam->getKey()]);
    $group->members()->sync([$this->consolidationTeam->getKey(), $this->consolidationOther->getKey()]);
    $this->consolidationOwner->load('teams');
    expect((new ConsolidatedReports())->visibleGroups())->toHaveKey($group->getKey());
    $screen = Livewire::test(ConsolidatedReports::class)->set('data', ['consolidation_group_id' => $group->getKey(), 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])
        ->call('generate');
    expect($screen->get('profitAndLoss'))->not->toBeNull();
    $this->consolidationOther->users()->detach($this->consolidationOwner);
    $screen->call('generate')->assertSet('profitAndLoss', null)->assertSet('balanceSheet', null)->assertSet('cashFlow', null);
    expect((new ConsolidatedReports())->visibleGroups())->not->toHaveKey($group->getKey());
});

it('validates member authority before saving and stamps the selected owner without a Filament tenant', function (): void {
    $this->consolidationOther->users()->attach($this->consolidationOwner, ['role' => 'viewer']);
    Livewire::test(CreateConsolidationGroup::class)->fillForm(['name' => 'Forged group', 'members' => [$this->consolidationTeam->getKey(), $this->consolidationOther->getKey()]])
        ->call('create')->assertHasFormErrors(['members']);
    expect(ConsolidationGroup::count())->toBe(0);
    $this->consolidationOther->users()->updateExistingPivot($this->consolidationOwner, ['role' => 'accountant']);
    Livewire::test(CreateConsolidationGroup::class)->fillForm(['name' => 'Authorized group', 'members' => [$this->consolidationTeam->getKey(), $this->consolidationOther->getKey()]])
        ->set('data.owner_team_id', $this->consolidationOther->getKey())->call('create')->assertHasNoFormErrors();
    $group = ConsolidationGroup::sole();
    expect($group->owner_team_id)->toBe($this->consolidationTeam->getKey())->and($group->members()->count())->toBe(2);
});

it('requires an accounting role to mutate a group and rechecks an open edit screen', function (): void {
    $member = User::factory()->create(['current_team_id' => $this->consolidationTeam->getKey()]);
    $this->consolidationTeam->users()->attach($member, ['role' => 'accountant']);
    $group = ConsolidationGroup::create(['name' => 'Preserved group', 'owner_team_id' => $this->consolidationTeam->getKey()]);
    $group->members()->attach($this->consolidationTeam);
    $this->actingAs($member);
    $screen = Livewire::test(EditConsolidationGroup::class, ['record' => $group->getRouteKey()])->assertSuccessful()->set('data.name', 'Unauthorized edit');
    $this->consolidationTeam->users()->updateExistingPivot($member, ['role' => 'viewer']);
    expect(ConsolidationGroupResource::canCreate())->toBeFalse()->and(ConsolidationGroupResource::canDelete($group))->toBeFalse();
    $screen->call('save')->assertForbidden();
    expect($group->fresh()->name)->toBe('Preserved group');
    $this->consolidationTeam->users()->detach($member);
    Livewire::test(EditConsolidationGroup::class, ['record' => $group->getRouteKey()])->assertNotFound();
});

it('displays a validation error without partial results when member currencies cannot be combined', function (): void {
    $this->consolidationOther->users()->attach($this->consolidationOwner, ['role' => 'accountant']);
    $group = ConsolidationGroup::create(['name' => 'Currency review', 'owner_team_id' => $this->consolidationTeam->getKey()]);
    $group->members()->sync([$this->consolidationTeam->getKey(), $this->consolidationOther->getKey()]);
    foreach ([[$this->consolidationTeam, 'USD'], [$this->consolidationOther, 'EUR']] as [$team, $code]) {
        $currency = Currency::create(['code' => $code, 'name' => $code, 'symbol' => $code, 'is_default' => false]);
        Account::factory()->create(['team_id' => $team->getKey(), 'account_number' => 1000, 'account_type' => 'asset',
            'normal_balance' => 'debit', 'currency_id' => $currency->getKey()]);
    }
    Livewire::test(ConsolidatedReports::class)->set('data', ['consolidation_group_id' => $group->getKey(), 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])
        ->call('generate')->assertHasErrors(['data.consolidation_group_id'])
        ->assertSet('profitAndLoss', null)->assertSet('balanceSheet', null)->assertSet('cashFlow', null);
});

it('saves an ordinary group rename with authorized members without touching any company ledger', function (): void {
    $this->consolidationOther->users()->attach($this->consolidationOwner, ['role' => 'accountant']);
    $ownerId = $this->consolidationTeam->getKey();
    $memberId = $this->consolidationOther->getKey();
    $group = ConsolidationGroup::create(['name' => 'Earlier synthetic label', 'owner_team_id' => $ownerId]);
    $group->members()->attach($ownerId);

    Livewire::test(EditConsolidationGroup::class, ['record' => $group->getRouteKey()])
        ->fillForm(['name' => 'Updated synthetic consolidation label', 'members' => [$ownerId, $memberId]])
        ->call('save')->assertHasNoFormErrors();

    expect($group->fresh()->name)->toBe('Updated synthetic consolidation label')
        ->and($group->fresh()->owner_team_id)->toBe($ownerId)
        ->and($group->members()->orderBy('teams.id')->pluck('teams.id')->all())->toBe([$ownerId, $memberId])
        ->and(JournalEntry::count())->toBe(0);
});

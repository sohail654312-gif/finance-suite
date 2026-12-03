<?php

declare(strict_types=1);

use App\Filament\App\Resources\ApprovalRules\ApprovalRuleResource;
use App\Filament\App\Resources\ApprovalRules\Pages\CreateApprovalRule;
use App\Filament\App\Resources\ApprovalRules\Pages\EditApprovalRule;
use App\Filament\App\Resources\ApprovalRules\Pages\ListApprovalRules;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $this->policyUiTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->policyUiOwner = $owner->fresh();
    $this->actingAs($this->policyUiOwner);
    setPermissionsTeamId($this->policyUiTeam->getKey());
    Role::findOrCreate('manager', 'web');
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
    $this->policyUiData = ['approvable_type' => 'BillPayment', 'min_amount' => '0.01', 'steps' => ['manager'], 'is_active' => true];
});

it('configures supplier payment review through the real form for the persisted owner team', function (string $actor): void {
    if ($actor === 'admin') {
        $admin = User::factory()->create(['current_team_id' => $this->policyUiTeam->getKey()]);
        $this->policyUiTeam->users()->attach($admin, ['role' => 'admin']);
        $this->actingAs($admin);
    }
    Livewire::test(CreateApprovalRule::class)->fillForm($this->policyUiData)->set('data.team_id', 999999)
        ->call('create')->assertHasNoFormErrors();
    $rule = ApprovalRule::sole();
    expect($rule->team_id)->toBe($this->policyUiTeam->getKey())->and($rule->approvable_type)->toBe('BillPayment')
        ->and($rule->min_amount)->toBe('0.01')->and($rule->steps)->toBe(['manager']);
})->with(['owner', 'admin']);

it('does not let accounting writers or viewers alter their own approval requirements', function (string $role): void {
    $rule = ApprovalRule::create($this->policyUiData + ['team_id' => $this->policyUiTeam->getKey()]);
    $member = User::factory()->create(['current_team_id' => $this->policyUiTeam->getKey()]);
    $this->policyUiTeam->users()->attach($member, ['role' => $role]);
    $this->actingAs($member);
    expect(ApprovalRuleResource::canCreate())->toBeFalse()->and(ApprovalRuleResource::canDelete($rule))->toBeFalse()
        ->and(ApprovalRuleResource::canDeleteAny())->toBeFalse();
    Livewire::test(CreateApprovalRule::class)->assertForbidden();
    Livewire::test(EditApprovalRule::class, ['record' => $rule->getRouteKey()])->assertForbidden();
    expect($rule->fresh()->is_active)->toBeTrue();
})->with(['accountant', 'viewer']);

it('hides foreign policies and ignores a stale selected team relation', function (): void {
    $mine = ApprovalRule::create($this->policyUiData + ['team_id' => $this->policyUiTeam->getKey()]);
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $foreign = ApprovalRule::create($this->policyUiData + ['team_id' => $other->getKey()]);
    Livewire::test(ListApprovalRules::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$foreign]);
    Livewire::test(EditApprovalRule::class, ['record' => $foreign->getRouteKey()])->assertNotFound();
    $this->policyUiOwner->load('currentTeam', 'teams');
    DB::table('users')->where('id', $this->policyUiOwner->getKey())->update(['current_team_id' => $other->getKey()]);
    expect(ApprovalRuleResource::getEloquentQuery()->count())->toBe(0)->and(ApprovalRuleResource::canCreate())->toBeFalse();
});

it('rejects reviewer and fallback roles from another team before saving', function (): void {
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    Role::forceCreate(['team_id' => $other->getKey(), 'name' => 'foreign_review_role', 'guard_name' => 'web']);
    $data = $this->policyUiData;
    $data['steps'] = ['foreign_review_role'];
    Livewire::test(CreateApprovalRule::class)->fillForm($data)->call('create')->assertHasFormErrors(['steps']);
    $data = $this->policyUiData;
    $data['fallback_role'] = 'foreign_review_role';
    Livewire::test(CreateApprovalRule::class)->fillForm($data)->call('create')->assertHasFormErrors(['fallback_role']);
    expect(ApprovalRule::count())->toBe(0);
});

it('rejects a fractional cent threshold through the actual policy form', function (): void {
    $data = $this->policyUiData;
    $data['min_amount'] = '0.001';
    Livewire::test(CreateApprovalRule::class)->fillForm($data)->call('create')->assertHasFormErrors(['min_amount']);
    expect(ApprovalRule::count())->toBe(0);
});

it('rechecks policy administration authority on an already open edit screen', function (): void {
    $rule = ApprovalRule::create($this->policyUiData + ['team_id' => $this->policyUiTeam->getKey()]);
    $admin = User::factory()->create(['current_team_id' => $this->policyUiTeam->getKey()]);
    $this->policyUiTeam->users()->attach($admin, ['role' => 'admin']);
    $this->actingAs($admin);
    $screen = Livewire::test(EditApprovalRule::class, ['record' => $rule->getRouteKey()])->assertSuccessful()->set('data.is_active', false);
    $this->policyUiTeam->users()->updateExistingPivot($admin, ['role' => 'accountant']);
    $screen->call('save')->assertForbidden();
    expect($rule->fresh()->is_active)->toBeTrue();
});

it('retains policy review history while allowing deactivation and unused policy cleanup', function (): void {
    $rule = ApprovalRule::create(['team_id' => $this->policyUiTeam->getKey(), 'approvable_type' => 'Bill', 'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $bill = Bill::factory()->create(['team_id' => $this->policyUiTeam->getKey(), 'total_amount' => '10.01']);
    $bill->submitForApproval();
    expect(fn () => $rule->deleteQuietly())->toThrow(DomainException::class, 'deactivated');
    $unused = ApprovalRule::create($this->policyUiData + ['team_id' => $this->policyUiTeam->getKey()]);
    Livewire::test(ListApprovalRules::class)->selectTableRecords([$rule, $unused])->callAction(TestAction::make('delete')->table()->bulk());
    expect($unused->fresh())->toBeNull()->and($rule->fresh())->not->toBeNull()->and(ApprovalRequest::count())->toBe(1);
    Livewire::test(EditApprovalRule::class, ['record' => $rule->getRouteKey()])->fillForm(['is_active' => false])->call('save')->assertHasNoFormErrors();
    expect($rule->fresh()->is_active)->toBeFalse()->and(ApprovalRequest::count())->toBe(1);
});

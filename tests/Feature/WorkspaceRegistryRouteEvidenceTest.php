<?php

declare(strict_types=1);

use App\Filament\App\Resources\Tenants\Pages\EditTenant;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Liberu\Foundation\OrganizationsFilament\Resources\TeamResource\Pages\CreateTeam;
use Liberu\Foundation\OrganizationsFilament\Resources\TeamResource\Pages\EditTeam;
use Livewire\Livewire;

it('keeps the canonical registered team administration routes and the native workspace registry route', function (): void {
    $routes = Route::getRoutes();
    expect($routes->getByName('filament.admin.resources.teams.create')?->getActionName())->toContain(CreateTeam::class)
        ->and($routes->getByName('filament.admin.resources.teams.edit')?->getActionName())->toContain(EditTeam::class)
        ->and($routes->getByName('filament.app.resources.tenants.edit')?->getActionName())->toContain(EditTenant::class);
});

it('opens the actual workspace registry detail without duplicating the current team or changing its profile', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $before = $team->fresh()->getRawOriginal();
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);

    Livewire::test(EditTenant::class, ['record' => $team->getRouteKey()])
        ->assertSuccessful()->assertActionExists('delete');

    expect($team->fresh()->getRawOriginal())->toBe($before)
        ->and($owner->fresh()->current_team_id)->toBe($team->getKey())
        ->and($owner->ownedTeams()->count())->toBe(1);
    Http::assertNothingSent();
});

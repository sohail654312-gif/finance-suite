<?php

declare(strict_types=1);

use App\Http\Middleware\TeamsPermission;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

it('checks the historical staff component without installing it into the application router', function (string $scenario): void {
    if ($scenario !== 'guest') {
        $user = User::factory()->create();
        if ($scenario !== 'no workspace') {
            $team = app(TeamManagementService::class)->createPersonalTeamForUser($user);
            setPermissionsTeamId($team->getKey());
        }
        $role = match ($scenario) {
            'admin' => 'admin',
            'ordinary user' => 'viewer',
            default => 'accountant',
        };
        $user->assignRole(Role::findOrCreate($role, 'web'));
        if ($scenario === 'may view reports') {
            $user->givePermissionTo(Permission::findOrCreate('view_reports', 'web'));
        }
        $this->actingAs($user->fresh());
    }

    $route = new Route('GET', '/legacy-synthetic-report', static fn (): Response => response('synthetic report'));
    $route->name('reports.summary');
    $request = Request::create('/legacy-synthetic-report');
    $route->bind($request);
    $request->setRouteResolver(static fn (): Route => $route);
    $passes = 0;
    $response = app(TeamsPermission::class)->handle($request, static function () use (&$passes): Response {
        $passes++;

        return response('synthetic report');
    });

    if (in_array($scenario, ['admin', 'may view reports'], true)) {
        expect($passes)->toBe(1)->and($response->getContent())->toBe('synthetic report')
            ->and(session()->has('error'))->toBeFalse();
    } else {
        expect($passes)->toBe(0)->and($response->getStatusCode())->toBe(302);
        expect(session()->get('error'))->toBe(match ($scenario) {
            'guest' => 'You must be logged in to access this area.',
            'ordinary user' => 'You do not have permission to access this area.',
            'no workspace' => 'You must be part of a team to access this area.',
            default => 'You do not have permission to perform this action.',
        });
    }
})->with(['guest', 'admin', 'ordinary user', 'no workspace', 'may view reports', 'no report permission']);

it('takes a member back to the current workspace when a normally reachable historical bookmark belongs to a previous workspace', function (): void {
    $user = User::factory()->create();
    $teams = app(TeamManagementService::class);
    $current = $teams->createPersonalTeamForUser($user);
    $previous = $teams->createPersonalTeamForUser(User::factory()->create());
    $previous->users()->attach($user, ['role' => 'accountant']);
    setPermissionsTeamId($current->getKey());
    $user->assignRole(Role::findOrCreate('accountant', 'web'));
    $this->actingAs($user->fresh());

    Routes::get('/test-only/legacy-staff/{tenant}', static fn (): Response => response('legacy landing'))->name('staff.dashboard');
    Routes::getRoutes()->refreshNameLookups();
    $route = new Route('GET', '/test-only/legacy-staff/{tenant}/reports', static fn (): Response => response('stale report'));
    $route->name('reports.summary');
    $request = Request::create('/test-only/legacy-staff/'.$previous->getKey().'/reports');
    $route->bind($request);
    $request->setRouteResolver(static fn (): Route => $route);

    $response = app(TeamsPermission::class)->handle($request, static fn (): Response => response('stale report'));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe(route('staff.dashboard', ['tenant' => $current->getKey()]))
        ->and($user->fresh()->current_team_id)->toBe($current->getKey());
});

<?php

declare(strict_types=1);

use App\Models\Team;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

it('links sign in to sign up only when self-registration is enabled', function (): void {
    $this->get('/login')->assertOk()->assertSee(route('register'))->assertSee('Sign up');
    config(['fortify.features' => array_values(array_diff(config('fortify.features'), [Features::registration()]))]);
    $this->get('/login')->assertOk()->assertDontSee('New to Finance Suite?')->assertDontSee('Sign up');
});

it('signs up a new business into an isolated workspace without granting system administration', function (): void {
    Notification::fake();
    $otherUser = User::factory()->create();
    $otherTeam = app(TeamManagementService::class)->createPersonalTeamForUser($otherUser);

    $this->post('/register', [
        'name' => 'Sample Finance Owner',
        'email' => 'new-finance@example.test',
        'password' => 'Synthetic-Registration-42!',
        'password_confirmation' => 'Synthetic-Registration-42!',
        'role' => 'super_admin',
        'current_team_id' => $otherTeam->getKey(),
        'terms' => '1',
    ])->assertSessionHasNoErrors()->assertRedirect('/app');

    $newUser = User::query()->where('email', 'new-finance@example.test')->sole();
    $newTeam = Team::query()->where('user_id', $newUser->getKey())->sole();
    $this->assertAuthenticatedAs($newUser);
    expect(Hash::check('Synthetic-Registration-42!', $newUser->getAuthPassword()))->toBeTrue()
        ->and($newUser->isSuperAdmin())->toBeFalse()
        ->and($newUser->hasAdminAccess())->toBeFalse()
        ->and((int) $newUser->current_team_id)->toBe((int) $newTeam->getKey())
        ->and($newUser->belongsToTeam($otherTeam))->toBeFalse();
    $this->get('/app')->assertRedirect('/app/account-setup');
    $this->get('/app/account-setup')->assertOk();
});

it('rejects a duplicate signup without creating another workspace or authenticating', function (): void {
    Notification::fake();
    User::factory()->create(['email' => 'existing-finance@example.test']);
    $previousTeams = Team::count();

    $this->post('/register', [
        'name' => 'Duplicate Finance Owner',
        'email' => 'existing-finance@example.test',
        'password' => 'Synthetic-Registration-42!',
        'password_confirmation' => 'Synthetic-Registration-42!',
        'terms' => '1',
    ])->assertSessionHasErrors('email');
    $this->assertGuest();
    expect(Team::count())->toBe($previousTeams);
});

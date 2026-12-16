<?php

declare(strict_types=1);

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Middleware\TrustHosts;
use App\Models\ConnectedAccount;
use App\Models\User;
use App\Policies\ConnectedAccountPolicy;
use App\Services\TeamManagementService;
use App\View\Components\AppLayout;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Jetstream\Features;

class SyntheticCoverageVerifyingProfile extends User implements MustVerifyEmailContract
{
    use MustVerifyEmail;

    protected $table = 'users';
}

it('keeps approved login metadata isolated by owner without making a provider call', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $other = User::factory()->create(['current_team_id' => null]);
    $this->actingAs($owner->fresh());
    $account = ConnectedAccount::forceCreate([
        'provider' => 'synthetic-provider', 'provider_id' => 'synthetic-id', 'name' => 'Synthetic sign-in identity',
        'email' => 'synthetic-provider@example.test', 'token' => 'synthetic-noncredential',
    ])->refresh();
    $policy = app(ConnectedAccountPolicy::class);
    $before = $account->getRawOriginal();

    expect((int) $account->user_id)->toBe((int) $owner->getKey())
        ->and($policy->viewAny($owner->fresh()))->toBeTrue()
        ->and($policy->create($owner->fresh()))->toBeTrue()
        ->and($policy->viewAny($other))->toBeFalse()
        ->and($policy->create($other))->toBeFalse();
    foreach (['view', 'update', 'delete'] as $decision) {
        expect($policy->{$decision}($owner->fresh(), $account))->toBeTrue()
            ->and($policy->{$decision}($other, $account))->toBeFalse();
    }
    expect($account->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});

it('sends only a fake verification notice after a historically email-verified profile successfully saves a new address', function (): void {
    Notification::fake();
    $regular = User::factory()->create(['name' => 'Synthetic original', 'email' => 'synthetic-verify-old@example.test',
        'email_verified_at' => now()]);
    $owner = SyntheticCoverageVerifyingProfile::findOrFail($regular->getKey());

    app(UpdateUserProfileInformation::class)->update($owner, [
        'name' => 'Synthetic revised', 'email' => 'synthetic-verify-new@example.test',
    ]);
    $fresh = $owner->fresh();
    expect($fresh->name)->toBe('Synthetic revised')
        ->and($fresh->email)->toBe('synthetic-verify-new@example.test')
        ->and($fresh->email_verified_at)->toBeNull();
    Notification::assertSentTo($owner, VerifyEmail::class);
});

it('respects the explicitly configured host family without registering any middleware', function (): void {
    config(['app.url' => 'https://accounting.synthetic.test']);
    $application = app();
    // TrustHosts deliberately does not register host rules in the real test
    // application; inspect the legacy configuration callback directly.
    $application->detectEnvironment(static fn (): string => 'production');
    try {
        $middleware = app(TrustHosts::class);
        $patterns = array_values(array_filter($middleware->hosts()));
        expect($patterns)->toHaveCount(1)
            ->and(preg_match('~'.$patterns[0].'~D', 'accounting.synthetic.test'))->toBe(1)
            ->and(preg_match('~'.$patterns[0].'~D', 'sub.accounting.synthetic.test'))->toBe(1)
            ->and(preg_match('~'.$patterns[0].'~D', 'other.synthetic.test'))->toBe(0);
    } finally {
        $application->detectEnvironment(static fn (): string => 'testing');
    }
});

it('renders the retained Blade layout slot used by the older profile and team screens', function (): void {
    $this->withoutVite();
    $layout = app(AppLayout::class)->render();
    expect($layout->name())->toBe('layouts.app')
        ->and($layout->render())->toContain('</html>');
});

it('lets a workspace owner open the team registration capability only when that Jetstream feature is enabled', function (): void {
    $owner = User::factory()->create();
    $first = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $owner = $owner->fresh();

    $flags = config('jetstream.features', []);
    config(['jetstream.features' => [...$flags, Features::teams()]]);
    expect($owner->canCreateTeams())->toBeTrue();

    config(['jetstream.features' => array_values(array_diff($flags, [Features::teams()]))]);
    expect($owner->canCreateTeams())->toBeFalse()
        ->and($owner->fresh()->current_team_id)->toBe($first->getKey())
        ->and($owner->ownedTeams()->count())->toBe(1);
});

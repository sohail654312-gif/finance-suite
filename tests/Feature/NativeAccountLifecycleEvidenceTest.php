<?php

declare(strict_types=1);

use App\Actions\Jetstream\DeleteTeam;
use App\Actions\Jetstream\DeleteUserWithTeams;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Team;
use App\Models\User;
use App\Observers\InvoiceObserver;
use App\Providers\FortifyServiceProvider;
use App\Services\TeamManagementService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;

it('creates and selects one personal workspace for a synthetic completed registration even when retried', function (): void {
    Notification::fake();
    $account = User::factory()->create(['current_team_id' => null]);
    event(new Registered($account));
    event(new Registered($account->fresh()));

    $fresh = $account->fresh();
    $personal = $fresh->ownedTeams()->where('personal_team', true)->sole();

    expect((int) $fresh->current_team_id)->toBe((int) $personal->getKey())
        ->and((int) $personal->user_id)->toBe((int) $fresh->getKey());
    Notification::assertNothingSent();
});

it('uses the existing login and two-factor rate policies for separate synthetic sessions without attempting a login', function (): void {
    // Select the retained host policy when testing the host provider itself.
    (new FortifyServiceProvider($this->app))->boot();
    $login = RateLimiter::limiter('login');
    $verification = RateLimiter::limiter('two-factor');
    $session = app('session.store');
    $request = Request::create('/synthetic/login', 'POST', ['email' => 'SYNTHETIC-LOGIN@EXAMPLE.TEST']);
    $request->setLaravelSession($session);

    $session->put('login.id', 77881);
    $first = $verification($request);
    $session->put('login.id', 77882);
    $second = $verification($request);
    expect($first->maxAttempts)->toBe(5)
        ->and($second->key)->not->toBe($first->key)
        ->and($login($request)->maxAttempts)->toBe(5)
        ->and($login($request)->key)->toStartWith('synthetic-login@example.test|');
});

it('cleans up a disposable account using the legacy team-aware action while keeping another owner’s workspace', function (): void {
    $teams = app(TeamManagementService::class);
    $account = User::factory()->create();
    $owned = $teams->createPersonalTeamForUser($account);
    $other = $teams->createPersonalTeamForUser(User::factory()->create());
    $other->users()->attach($account, ['role' => 'editor']);
    $account->createToken('synthetic test token', ['read']);
    config(['jetstream.features' => [...config('jetstream.features', []), Features::profilePhotos()]]);
    $disk = Storage::fake(config('jetstream.profile_photo_disk'));
    $disk->put('profile-photos/synthetic-local.png', 'synthetic avatar');
    $account->forceFill(['profile_photo_path' => 'profile-photos/synthetic-local.png'])->save();

    (new DeleteUserWithTeams(app(DeleteTeam::class)))->delete($account->fresh());

    expect(User::find($account->getKey()))->toBeNull()
        ->and(Team::find($owned->getKey()))->toBeNull()
        ->and($other->fresh())->not->toBeNull()
        ->and($other->users()->count())->toBe(0)
        ->and($account->tokens()->count())->toBe(0);
    $disk->assertMissing('profile-photos/synthetic-local.png');
});

it('keeps correct record and workspace evidence for observers explicitly registered by legacy consumers', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $events = Invoice::getEventDispatcher();
    Invoice::setEventDispatcher(clone $events);
    try {
        Invoice::observe(InvoiceObserver::class);
        $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'total_amount' => '10.10']);
        $invoice->update(['total_amount' => '12.12']);
        $invoice->delete();
    } finally {
        Invoice::setEventDispatcher($events);
    }
    $rows = AuditLog::query()->where('auditable_type', Invoice::class)->where('auditable_id', $invoice->getKey())->orderBy('id')->get();
    expect($rows->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
        ->and($rows->pluck('team_id')->unique()->values()->all())->toEqual([$team->getKey()])
        ->and($rows->pluck('user_id')->unique()->values()->all())->toEqual([$owner->getKey()])
        ->and($rows[0]->old_values)->toBeNull()
        ->and((float) $rows[1]->old_values['total_amount'])->toBe(10.10)
        ->and((float) $rows[1]->new_values['total_amount'])->toBe(12.12)
        ->and($rows[2]->new_values)->toBeNull();
});

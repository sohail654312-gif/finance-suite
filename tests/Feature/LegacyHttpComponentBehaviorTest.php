<?php

declare(strict_types=1);

use App\Http\Controllers\LoginController;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\RoleBasedRedirect;
use App\Http\Middleware\ScreeningDataEncryptor;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

it('leaves the legacy guest page available to a guest and redirects signed-in roles to their configured landing', function (?string $role, ?string $path): void {
    // These components are retained for legacy consumers; no live routes are
    // enabled by this test, and a redirect is not a permission grant.
    if ($path !== null) {
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }
        $this->actingAs($user);
    }

    $request = Request::create('/legacy-sign-in', 'GET');
    $passed = 0;
    $response = app(RedirectIfAuthenticated::class)->handle($request, function () use (&$passed): Response {
        $passed++;

        return response('guest form');
    }, 'web');

    if ($path === null) {
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toBe('guest form')
            ->and($passed)->toBe(1);
    } else {
        expect($response->getStatusCode())->toBe(302)
            ->and(parse_url($response->headers->get('Location'), PHP_URL_PATH))->toBe($path)
            ->and($passed)->toBe(0);
    }
})->with([[null, null], ['admin', '/admin'], ['synthetic-clerk', '/synthetic-clerk'], [null, RouteServiceProvider::HOME]]);

it('returns a legacy signed-in landing only when different and leaves tenant routes alone', function (?string $role, string $from, ?string $path): void {
    if ($role !== 'guest') {
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }
        $this->actingAs($user);
    }

    $response = app(RoleBasedRedirect::class)->handle(Request::create($from), static fn (): Response => response('original page'));
    if ($path === null) {
        expect($response->getContent())->toBe('original page')->and($response->getStatusCode())->toBe(200);
    } else {
        expect(parse_url($response->headers->get('Location'), PHP_URL_PATH))->toBe($path)
            ->and($response->getStatusCode())->toBe(302);
    }
})->with([
    ['guest', '/dashboard', null], ['admin', '/tenant/synthetic/summary', null],
    ['admin', '/dashboard', '/admin'], ['admin', '/admin/account', null],
    ['synthetic-clerk', '/dashboard', '/synthetic-clerk'], ['synthetic-clerk', '/synthetic-clerk/prefs', null],
    [null, '/dashboard', null],
]);

it('encrypts only the legacy screening fields with synthetic data and preserves empty responses', function (): void {
    $middleware = app(ScreeningDataEncryptor::class);
    $request = Request::create('/legacy-synthetic-screening');
    $payload = [
        'background_check_status' => 'synthetic-complete',
        'credit_report_status' => 'synthetic-pending',
        'rental_history_status' => 'synthetic-unavailable',
        'summary' => 'Unchanged public notes',
    ];
    $actual = json_decode($middleware->handle($request, static fn (): Response => response()->json($payload))->getContent(), true, flags: JSON_THROW_ON_ERROR);
    foreach (array_slice($payload, 0, 3, true) as $field => $value) {
        expect($actual[$field])->not->toBe($value)
            ->and(Crypt::decryptString($actual[$field]))->toBe($value);
    }
    expect($actual['summary'])->toBe($payload['summary']);
    $empty = $middleware->handle($request, static fn (): Response => response()->noContent());
    expect($empty->getStatusCode())->toBe(204)->and($empty->getContent())->toBe('');
});

it('uses the explicitly supplied legacy guard for ordinary sign-in and preserves generic failure wording', function (bool $accepted): void {
    Route::middleware('web')->post('/test-only/legacy-signin', [LoginController::class, 'login']);
    $guard = Mockery::mock(StatefulGuard::class);
    Auth::extend('synthetic-legacy', static fn () => $guard);
    config(['auth.guards.admin' => ['driver' => 'synthetic-legacy']]);
    // The guard is supplied by the historical integrator. It is isolated here;
    // the supported app's own Filament authentication route isn't changed.
    $inputs = ['email' => 'synthetic-legacy@example.test', 'password' => 'synthetic-test-credential'];
    $guard->shouldReceive('attempt')->with($inputs)->once()->andReturn($accepted);

    $response = $this->from('/test-only/previous-page')->post('/test-only/legacy-signin', $inputs);
    if ($accepted) {
        $response->assertRedirect('/admin')->assertSessionHasNoErrors();
    } else {
        $response->assertRedirect('/test-only/previous-page')
            ->assertSessionHasErrors(['email' => 'The provided credentials do not match our records.']);
    }
})->with([true, false]);

it('invalidates the legacy session and drops non-authentication state on sign-out', function (): void {
    Route::middleware('web')->post('/test-only/legacy-signout', [LoginController::class, 'logout']);
    $guard = Mockery::mock(StatefulGuard::class);
    Auth::extend('synthetic-legacy', static fn () => $guard);
    config(['auth.guards.admin' => ['driver' => 'synthetic-legacy']]);
    $guard->shouldReceive('logout')->once();

    $this->withSession(['synthetic-profile-marker' => 'old'])->post('/test-only/legacy-signout')
        ->assertRedirect('/admin/login')->assertSessionMissing('synthetic-profile-marker');
});

it('keeps the legacy login redirect browser-only for normal unauthenticated requests', function (): void {
    $legacy = new class(app('auth')) extends Authenticate
    {
        public function destination(Request $request): ?string
        {
            return $this->redirectTo($request);
        }
    };
    $web = Request::create('/synthetic-profile', server: ['HTTP_ACCEPT' => 'text/html']);
    $json = Request::create('/synthetic-invoices', server: ['HTTP_ACCEPT' => 'application/json']);

    expect($legacy->destination($web))->toBe(route('login'))
        ->and($legacy->destination($json))->toBeNull();
});

it('retains one canonical broadcasting authentication route after framework bootstrap', function (): void {
    Http::preventStrayRequests();
    $registered = Route::getRoutes()->match(Request::create('/broadcasting/auth', 'POST'));
    expect($registered->getActionName())->toContain('BroadcastController@authenticate')
        ->and($registered->gatherMiddleware())->toContain('web');
    $matching = collect(Route::getRoutes()->getRoutes())
        ->filter(static fn ($route): bool => $route->uri() === 'broadcasting/auth'
            && in_array('POST', $route->methods(), true));
    expect($matching)->toHaveCount(1);
    Http::assertNothingSent();
});

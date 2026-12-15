<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePremiumAccess;
use App\Http\Middleware\SecurityHeaders;
use App\Models\PremiumCatalog;
use App\Models\User;
use App\Services\SaasPremiumBillingService;
use App\Services\TeamManagementService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set([
        'premium.enabled' => true,
        'premium.secret' => 'sk_test_synthetic_not_a_real_secret',
        'premium.webhook_secret' => 'whsec_synthetic_fixture',
        'premium.trial_days' => 14,
    ]);
    $this->owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($this->owner);
    $this->billing = app(SaasPremiumBillingService::class);
});

it('does not request billing when disabled, unconfigured, or an unsupported interval is entered', function (): void {
    Http::fake();
    config()->set('premium.enabled', false);
    expect(fn () => $this->billing->createPortalSession($this->team, 'https://example.test/'))->toThrow(RuntimeException::class, 'SaaS Premium is disabled.');
    config()->set(['premium.enabled' => true, 'premium.secret' => '']);
    expect(fn () => $this->billing->createPortalSession($this->team, 'https://example.test/'))->toThrow(RuntimeException::class, 'Stripe Premium billing is not configured.');
    config()->set('premium.secret', 'sk_test_synthetic_not_a_real_secret');
    expect(fn () => $this->billing->createCheckoutSession($this->team, 'daily', 'https://example.test/ok', 'https://example.test/cancel'))
        ->toThrow(RuntimeException::class, 'Premium billing interval must be monthly or yearly.');
    expect(fn () => $this->billing->createPortalSession($this->team, 'https://example.test/'))
        ->toThrow(RuntimeException::class, 'This team does not have a Stripe customer yet.');
    Http::assertNothingSent();
    expect(PremiumCatalog::count())->toBe(0)->and($this->team->fresh()->stripe_customer_id)->toBeNull();
});

it('uses the saved Stripe customer for the portal and never changes entitlement on provider error', function (): void {
    $this->team->forceFill(['stripe_customer_id' => 'cus_synthetic_portal', 'premium_status' => 'active'])->save();
    Http::fake(['https://api.stripe.com/v1/billing_portal/sessions' => Http::sequence()
        ->push(['url' => 'https://portal.stripe.test/synthetic'])
        ->push(['error' => ['message' => 'provider unavailable']], 503)]);
    expect($this->billing->createPortalSession($this->team, 'https://example.test/billing')['url'])->toBe('https://portal.stripe.test/synthetic');
    expect(fn () => $this->billing->createPortalSession($this->team, 'https://example.test/billing'))
        ->toThrow(RuntimeException::class, 'Stripe request failed: provider unavailable');
    Http::assertSent(fn ($request): bool => $request['customer'] === 'cus_synthetic_portal' && $request['return_url'] === 'https://example.test/billing');
    expect($this->team->fresh()->premium_status)->toBe('active');
});

it('does not persist fabricated Stripe catalog or customer identifiers when success responses omit them', function (string $stage, string $message): void {
    $fakes = ['https://api.stripe.com/v1/products' => Http::response($stage === 'product' ? [] : ['id' => 'prod_synthetic'])];
    $fakes['https://api.stripe.com/v1/prices'] = Http::sequence()->push($stage === 'price' ? [] : ['id' => 'price_month'])->push(['id' => 'price_year']);
    $fakes['https://api.stripe.com/v1/customers'] = Http::response([]);
    Http::fake($fakes);
    expect(fn () => $this->billing->createCheckoutSession($this->team, 'monthly', 'https://example.test/ok', 'https://example.test/cancel'))
        ->toThrow(RuntimeException::class, $message);
    expect(PremiumCatalog::count())->toBe($stage === 'customer' ? 1 : 0)
        ->and($this->team->fresh()->stripe_customer_id)->toBeNull();
    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/checkout/sessions'));
})->with([
    ['product', 'Stripe did not return a Premium product id.'],
    ['price', 'Stripe did not return a Premium price id.'],
    ['customer', 'Stripe did not return a customer id.'],
]);

it('records a synthetic checkout once and refuses stale or malformed events without changing access', function (): void {
    $this->team->forceFill(['stripe_customer_id' => 'cus_synthetic_hook'])->save();
    $hook = function (array $event, int $age = 0): void {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $t = time() - $age;
        $this->billing->handleWebhook($payload, 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, 'whsec_synthetic_fixture'));
    };
    $event = ['id' => 'evt_synthetic_checkout', 'type' => 'checkout.session.completed', 'data' => ['object' => [
        'customer' => 'cus_synthetic_hook', 'subscription' => 'sub_synthetic_hook',
    ]]];
    expect(fn () => $hook($event, 301))->toThrow(RuntimeException::class, 'Invalid Stripe webhook signature.');
    expect(fn () => $hook(['type' => 'checkout.session.completed']))->toThrow(RuntimeException::class, 'Malformed Stripe webhook payload.');
    expect(fn () => $this->billing->handleWebhook('{}', null))->toThrow(RuntimeException::class, 'Invalid Stripe webhook signature.');
    expect($this->team->fresh()->stripe_subscription_id)->toBeNull();
    $missingCustomer = $event;
    unset($missingCustomer['data']['object']['customer']);
    $invalidWorkspace = $event;
    $invalidWorkspace['data']['object']['metadata'] = ['team_id' => 'synthetic-provider-not-configured'];
    foreach ([$missingCustomer, $invalidWorkspace] as $incomplete) {
        $hook($incomplete);
        expect($this->team->fresh()->stripe_subscription_id)->toBeNull()
            ->and($this->team->fresh()->premium_last_event_id)->toBeNull();
    }
    $hook($event);
    $state = $this->team->fresh()->getRawOriginal();
    $this->travel(1)->day();
    $hook($event);
    expect($this->team->fresh()->getRawOriginal())->toBe($state)
        ->and($state['stripe_subscription_id'])->toBe('sub_synthetic_hook')->and($state['premium_status'])->toBe('trialing');
});

it('leaves recovery and exports available while withholding premium workflows', function (): void {
    $this->team->forceFill(['premium_status' => 'past_due'])->save();
    $owner = $this->owner->fresh()->setRelation('currentTeam', $this->team->fresh());
    $middleware = app(EnsurePremiumAccess::class);
    $dispatch = static function (string $name) use ($middleware, $owner) {
        $request = Request::create('/synthetic');
        $route = new Route(['GET'], '/synthetic', fn () => response('synthetic'));
        $route->name($name);
        $request->setUserResolver(fn () => $owner);
        $request->setRouteResolver(fn () => $route);

        return $middleware->handle($request, fn () => response('allowed'));
    };
    expect($dispatch('reports.export')->getStatusCode())->toBe(200)
        ->and($dispatch('billing.premium')->getStatusCode())->toBe(200)
        ->and($dispatch('accounts.edit')->getTargetUrl())->toBe(route('billing.premium'));
});

it('adds deployment CSP and strips upstream version headers in a staging-mode response', function (): void {
    $previous = app()->environment();
    try {
        app()->instance('env', 'staging');
        $response = app(SecurityHeaders::class)->handle(Request::create('/synthetic'), fn () => response('synthetic', 200, [
            'Server' => 'synthetic', 'X-Powered-By' => 'synthetic',
        ]));
        expect($response->headers->get('Content-Security-Policy'))->toContain("script-src 'self'", "form-action 'self'")
            ->and($response->headers->has('Server'))->toBeFalse()->and($response->headers->has('X-Powered-By'))->toBeFalse();
    } finally {
        app()->instance('env', $previous);
    }
});

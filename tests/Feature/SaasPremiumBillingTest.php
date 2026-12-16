<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePremiumAccess;
use App\Models\PremiumCatalog;
use App\Models\User;
use App\Services\SaasPremiumBillingService;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function premiumTeam(): array
{
    $user = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($user);
    $team->forceFill(['name' => 'Premium Team'])->save();

    return [$user->fresh(), $team->fresh()];
}

it('creates one Stripe product with monthly and yearly prices before checkout', function (): void {
    config()->set('premium.enabled', true);
    config()->set('premium.secret', 'sk_test_example');
    [$user, $team] = premiumTeam();

    Http::fake([
        'https://api.stripe.com/v1/products' => Http::response(['id' => 'prod_premium']),
        'https://api.stripe.com/v1/prices' => Http::sequence()
            ->push(['id' => 'price_monthly'])
            ->push(['id' => 'price_yearly']),
        'https://api.stripe.com/v1/customers' => Http::response(['id' => 'cus_team']),
        'https://api.stripe.com/v1/checkout/sessions' => Http::response(['url' => 'https://checkout.stripe.test/session']),
    ]);

    $response = $this->actingAs($user)->post(route('billing.premium.checkout'), ['interval' => 'year', '_token' => csrf_token()]);

    $response->assertRedirect('https://checkout.stripe.test/session');
    expect(PremiumCatalog::query()->sole()->toArray())->toMatchArray([
        'catalog_key' => 'premium',
        'stripe_product_id' => 'prod_premium',
        'stripe_monthly_price_id' => 'price_monthly',
        'stripe_yearly_price_id' => 'price_yearly',
    ]);
    expect($team->fresh()->stripe_customer_id)->toBe('cus_team');

    Http::assertSent(function (ClientRequest $request): bool {
        return $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $request['line_items'][0]['price'] === 'price_yearly'
            && $request['subscription_data']['trial_period_days'] === 14
            && $request['payment_method_collection'] === 'always';
    });
});

it('can start a cardless trial when explicitly configured', function (): void {
    config()->set('premium.enabled', true);
    config()->set('premium.secret', 'sk_test_example');
    config()->set('premium.card_required', false);
    [$user, $team] = premiumTeam();
    PremiumCatalog::query()->create([
        'catalog_key' => 'premium',
        'stripe_product_id' => 'prod_premium',
        'stripe_monthly_price_id' => 'price_monthly',
        'stripe_yearly_price_id' => 'price_yearly',
    ]);
    $team->forceFill(['stripe_customer_id' => 'cus_team'])->save();

    Http::fake(['https://api.stripe.com/v1/checkout/sessions' => Http::response(['url' => 'https://checkout.stripe.test/session'])]);

    $response = $this->actingAs($user)->post(route('billing.premium.checkout'), ['interval' => 'month', '_token' => csrf_token()]);

    $response->assertRedirect();
    Http::assertSent(fn (ClientRequest $request): bool => $request['payment_method_collection'] === 'if_required');
});

it('synchronizes Stripe subscription state per team and locks failed billing', function (): void {
    config()->set('premium.enabled', true);
    config()->set('premium.webhook_secret', 'whsec_example');
    [$user, $team] = premiumTeam();
    $team->forceFill(['stripe_customer_id' => 'cus_team'])->save();
    $event = [
        'id' => 'evt_subscription',
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_team',
            'customer' => 'cus_team',
            'status' => 'past_due',
            'trial_end' => null,
            'current_period_end' => now()->addMonth()->timestamp,
            'cancel_at_period_end' => false,
            'metadata' => ['team_id' => (string) $team->id],
            'items' => ['data' => [['price' => ['id' => 'price_monthly']]]],
        ]],
    ];
    $payload = json_encode($event, JSON_THROW_ON_ERROR);
    $timestamp = (string) time();
    $signature = $timestamp.'='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_example');

    $response = $this->postJson(route('stripe.webhook'), $event, ['Stripe-Signature' => 't='.$timestamp.',v1='.substr($signature, strlen($timestamp) + 1)]);

    $response->assertNoContent();
    expect($team->fresh()->premium_status)->toBe('past_due')
        ->and($team->fresh()->hasPremiumAccess())->toBeFalse();
});

it('does not expose the premium billing surface while Premium is disabled', function (): void {
    config()->set('premium.enabled', false);
    [$user] = premiumTeam();

    $this->actingAs($user)->get(route('billing.premium'))->assertNotFound();
});

it('only applies a billing event to the team that owns the Stripe customer', function (): void {
    config()->set('premium.webhook_secret', 'whsec_synthetic');
    [, $team] = premiumTeam();
    [, $otherTeam] = premiumTeam();
    $team->forceFill(['stripe_customer_id' => 'cus_owner', 'premium_status' => 'active'])->save();
    $otherTeam->forceFill(['stripe_customer_id' => 'cus_other', 'premium_status' => 'active'])->save();

    $event = [
        'id' => 'evt_failed', 'type' => 'invoice.payment_failed',
        'data' => ['object' => ['customer' => 'cus_owner', 'metadata' => ['team_id' => (string) $otherTeam->getKey()]]],
    ];
    $send = function (array $event): void {
        $timestamp = time();
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_synthetic');
        app(SaasPremiumBillingService::class)->handleWebhook($payload, $signature);
    };
    $send($event);
    expect($team->fresh()->premium_status)->toBe('active')
        ->and($otherTeam->fresh()->premium_status)->toBe('active');

    unset($event['data']['object']['metadata']);
    $send($event);
    expect($team->fresh()->premium_status)->toBe('past_due')
        ->and($team->fresh()->premium_last_event_id)->toBe('evt_failed')
        ->and($otherTeam->fresh()->premium_status)->toBe('active');
});

it('shows the billing overview to active workspace members without initiating any paid action for them', function (): void {
    Http::preventStrayRequests();
    config(['premium.enabled' => true, 'premium.secret' => 'synthetic-stripe-secret']);
    [, $team] = premiumTeam();
    $team->forceFill(['stripe_customer_id' => 'cus_synthetic_owned'])->save();
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $team->users()->attach($member, ['role' => 'accountant', 'effective_until' => now()->addMinute()]);
    $this->actingAs($member->fresh());

    $this->get(route('billing.premium'))->assertOk()->assertSee('Only the workspace owner')
        ->assertDontSee('Start monthly trial')->assertDontSee('Manage billing securely in Stripe');
    $this->post(route('billing.premium.checkout'), ['interval' => 'month'])->assertForbidden();
    $this->post(route('billing.premium.portal'))->assertForbidden();
    $this->get(route('billing.premium.success'))->assertForbidden();
    $this->travel(2)->minutes();
    $this->get(route('billing.premium'))->assertForbidden();
    Http::assertNothingSent();
});

it('lets the active owner open the mocked billing portal without changing the current entitlement', function (): void {
    Http::preventStrayRequests();
    config(['premium.enabled' => true, 'premium.secret' => 'synthetic-stripe-secret']);
    [$owner, $team] = premiumTeam();
    $team->forceFill(['stripe_customer_id' => 'cus_synthetic_owned', 'premium_status' => 'active',
        'premium_current_period_ends_at' => now()->addDays(5)])->save();
    $before = $team->fresh()->getRawOriginal();
    Http::fake(['https://api.stripe.com/v1/billing_portal/sessions' => Http::response(['url' => 'https://billing.stripe.test/session'])]);
    $this->actingAs($owner);
    $this->get(route('billing.premium'))->assertOk()->assertSee('Manage billing securely in Stripe');
    $this->post(route('billing.premium.portal'))->assertRedirect('https://billing.stripe.test/session');
    expect($team->fresh()->getRawOriginal())->toBe($before)->and($team->fresh()->hasPremiumAccess())->toBeTrue();
    Http::assertSentCount(1);
    Http::assertSent(fn (ClientRequest $request): bool => ($request->data()['customer'] ?? null) === 'cus_synthetic_owned');
});

it('treats the ordinary return page as status messaging only and does not activate billing', function (): void {
    config()->set('premium.enabled', true);
    Http::preventStrayRequests();
    [$user, $team] = premiumTeam();
    $before = $team->getRawOriginal();

    $this->actingAs($user)->get(route('billing.premium.success'))
        ->assertRedirect(route('billing.premium'))
        ->assertSessionHas('status', 'Your Premium workspace is being activated.');

    expect($team->fresh()->getRawOriginal())->toBe($before)
        ->and(PremiumCatalog::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('lets an existing synthetic trial read its workspace without contacting billing or changing the trial', function (): void {
    config()->set('premium.enabled', true);
    Http::preventStrayRequests();
    [$user, $team] = premiumTeam();
    $team->forceFill(['premium_status' => 'trialing', 'premium_trial_ends_at' => now()->addDay()])->save();
    $before = $team->fresh()->getRawOriginal();

    $request = Request::create('/synthetic/workspace-report');
    $request->setUserResolver(static fn () => $user->fresh());
    $response = app(EnsurePremiumAccess::class)->handle($request, static fn () => response('ordinary report'));

    expect($response->getContent())->toBe('ordinary report')
        ->and($team->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});

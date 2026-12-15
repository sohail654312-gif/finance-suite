<?php

declare(strict_types=1);

use App\Models\QboConnection;
use App\Models\SageConnection;
use App\Models\User;
use App\Models\XeroConnection;
use App\Services\QuickBooksService;
use App\Services\SageService;
use App\Services\TeamManagementService;
use App\Services\XeroService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $teams = app(TeamManagementService::class);
    $this->owner = User::factory()->create();
    $this->a = $teams->createPersonalTeamForUser($this->owner);
    $this->b = $teams->createPersonalTeamForUser(User::factory()->create());
    DB::table('team_user')->insert(['team_id' => $this->b->id, 'user_id' => $this->owner->id, 'role' => 'accountant']);
    Sanctum::actingAs($this->owner->fresh());
});

it('issues a bounded workspace grant and requires the original authorized workspace to consume it', function (string $provider, string $service): void {
    $connector = $this->mock($service);
    $connector->shouldReceive('getAuthorizationUrl')->once()->with(Mockery::on(fn ($state): bool => is_string($state) && strlen($state) === 40))
        ->andReturn('https://provider.example.test/authorize');
    $connector->shouldNotReceive('handleCallback');
    $this->getJson("/api/{$provider}/connect")->assertOk()->assertJsonPath('authorization_url', 'https://provider.example.test/authorize');
    $grant = Cache::get("{$provider}_oauth_state:".$this->owner->id);
    expect($grant['team_id'])->toBe((int) $this->a->id)->and($grant['state'])->toBeString();

    $this->owner->forceFill(['current_team_id' => $this->b->id])->save();
    Sanctum::actingAs($this->owner->fresh());
    $query = http_build_query(['code' => 'synthetic-code', 'state' => $grant['state'], 'realmId' => 'synthetic-realm']);
    $this->getJson("/api/{$provider}/callback?{$query}")->assertForbidden();
    $this->assertNull(Cache::get("{$provider}_oauth_state:".$this->owner->id));
    Http::assertNothingSent();
})->with([['xero', XeroService::class], ['sage', SageService::class], ['qbo', QuickBooksService::class]]);

it('permits a viewer to list only own provider connection summaries but not to authorize, sync or disconnect', function (string $provider, string $model, string $providerKey, string $service): void {
    $connector = $this->mock($service);
    $connector->shouldNotReceive('getAuthorizationUrl')->shouldNotReceive('sync');
    $a = $model::create(['user_id' => $this->owner->id, 'team_id' => $this->a->id, $providerKey => 'synthetic-a', 'access_token' => 'local-fake-token']);
    $model::create(['user_id' => $this->owner->id, 'team_id' => $this->b->id, $providerKey => 'synthetic-b', 'access_token' => 'other-local-fake']);
    $viewer = User::factory()->create(['current_team_id' => $this->a->id]);
    DB::table('team_user')->insert(['team_id' => $this->a->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
    Sanctum::actingAs($viewer);

    $result = $this->getJson("/api/{$provider}/connections")->assertOk()->assertJsonCount(1, 'connections')
        ->assertJsonPath("connections.0.{$providerKey}", 'synthetic-a');
    expect($result->getContent())->not->toContain('local-fake-token', 'other-local-fake');
    $this->getJson("/api/{$provider}/connect")->assertForbidden();
    $this->postJson("/api/{$provider}/connections/{$a->id}/sync")->assertForbidden();
    $this->deleteJson("/api/{$provider}/connections/{$a->id}")->assertForbidden();
    expect($a->fresh()->getKey())->toBe($a->getKey());
    Http::assertNothingSent();
})->with([
    ['xero', XeroConnection::class, 'tenant_id', XeroService::class],
    ['sage', SageConnection::class, 'business_id', SageService::class],
    ['qbo', QboConnection::class, 'realm_id', QuickBooksService::class],
]);

it('returns only declared synthetic sync counts for an authorized accounting operator', function (string $provider, string $model, string $providerKey, string $service): void {
    $connection = $model::create(['user_id' => $this->owner->id, 'team_id' => $this->a->id, $providerKey => 'synthetic-workspace']);
    $counts = ['customers' => 1, 'vendors' => 2, 'invoices' => 3, 'accounts' => 4, 'bills' => 5, 'payments' => 6, 'estimates' => 7, 'credit_memos' => 8, 'transactions' => 9];
    $this->mock($service)->shouldReceive('sync')->once()->with(Mockery::on(fn ($row): bool => $row->is($connection)))->andReturn($counts);
    $json = ['success' => true];
    foreach ($counts as $name => $count) {
        $json[$name.'_synced'] = $count;
    }
    $this->postJson("/api/{$provider}/connections/{$connection->id}/sync")->assertOk()->assertExactJson($json);
    Http::assertNothingSent();
})->with([
    ['xero', XeroConnection::class, 'tenant_id', XeroService::class],
    ['sage', SageConnection::class, 'business_id', SageService::class],
    ['qbo', QboConnection::class, 'realm_id', QuickBooksService::class],
]);

it('does not recreate or move an existing QuickBooks connection when its organization belongs to another workspace', function (): void {
    $connection = QboConnection::create(['user_id' => $this->owner->id, 'team_id' => $this->b->id, 'realm_id' => 'synthetic-realm']);
    Cache::put('qbo_oauth_state:'.$this->owner->id, ['team_id' => (int) $this->a->id, 'state' => 'synthetic-state'], now()->addMinutes(5));

    $this->getJson('/api/qbo/callback?realmId=synthetic-realm&code=synthetic-code&state=synthetic-state')->assertConflict();
    expect(QboConnection::count())->toBe(1)->and((int) $connection->fresh()->team_id)->toBe((int) $this->b->id);
    Http::assertNothingSent();
});

it('rejects missing or expired workspace grants before calling the provider', function (string $provider, string $service): void {
    $this->mock($service)->shouldNotReceive('handleCallback');
    $this->getJson("/api/{$provider}/callback?code=synthetic&realmId=synthetic")
        ->assertUnprocessable()->assertJsonValidationErrors('state');
    Cache::put("{$provider}_oauth_state:".$this->owner->id, ['team_id' => (int) $this->a->id, 'state' => 'synthetic-expiring'], now()->addMinutes(10));
    $this->travel(11)->minutes();
    $this->getJson("/api/{$provider}/callback?code=synthetic&realmId=synthetic&state=synthetic-expiring")->assertForbidden();
    Http::assertNothingSent();
})->with([['xero', XeroService::class], ['sage', SageService::class], ['qbo', QuickBooksService::class]]);

it('does not persist a Sage or Xero connection when the fake provider returns no organization', function (string $provider, string $service, string $collectionKey): void {
    $key = $provider === 'sage' ? 'businesses_url' : 'connections_url';
    config()->set("services.{$provider}.client_id", 'synthetic-client');
    config()->set("services.{$provider}.client_secret", 'synthetic-secret');
    config()->set("services.{$provider}.redirect_uri", 'https://local.example.test/callback');
    config()->set("services.{$provider}.token_url", 'https://provider.example.test/token');
    config()->set("services.{$provider}.{$key}", 'https://provider.example.test/organizations');
    Http::fake([
        'https://provider.example.test/token' => Http::response(['access_token' => 'synthetic-token', 'refresh_token' => 'synthetic-refresh']),
        'https://provider.example.test/organizations' => Http::response($collectionKey === '' ? [] : [$collectionKey => []]),
    ]);

    expect(fn () => app($service)->handleCallback($this->owner->id, 'synthetic-code', $this->a->id))
        ->toThrow(RuntimeException::class, 'Provider did not return an organization identifier.');
    expect(SageConnection::count())->toBe(0)->and(XeroConnection::count())->toBe(0);
    Http::assertSentCount(2);
})->with([['xero', XeroService::class, ''], ['sage', SageService::class, '$items']]);

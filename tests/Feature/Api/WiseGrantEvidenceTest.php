<?php

declare(strict_types=1);

use App\Models\BankConnection;
use App\Models\User;
use App\Services\TeamManagementService;
use App\Services\WiseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['services.wise.environment' => 'sandbox', 'services.wise.client_id' => 'synthetic-client',
        'services.wise.client_secret' => 'synthetic-client-secret', 'services.wise.redirect_uri' => 'https://finance.test/wise']);
    $this->wiseGrantOwner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($this->wiseGrantOwner);
    $this->wiseGrantOwner->refresh();
    Sanctum::actingAs($this->wiseGrantOwner);
});

it('saves an initial mocked grant with the stated expiry, or leaves it unknown when omitted', function (?string $lifetime): void {
    expect(Cache::get('wise_oauth_state:'.$this->wiseGrantOwner->id))->toBeNull();
    $this->travelTo(now()->startOfSecond());
    $this->getJson('/api/wise/authorize')->assertOk();
    $grant = Cache::get('wise_oauth_state:'.$this->wiseGrantOwner->id);
    $payload = ['access_token' => 'synthetic-access', 'renewal' => 'ignored'];
    if ($lifetime !== null) {
        $payload['expires_in'] = $lifetime;
    }
    Http::fake(['*/oauth/v2/token' => Http::response($payload)]);

    $response = $this->postJson('/api/wise/callback', ['code' => 'synthetic-code', 'state' => $grant['state']]);
    $response->assertCreated();
    $stored = BankConnection::sole();
    expect($response->getContent())->not->toContain('synthetic-access')
        ->and($stored->wise_access_token)->toBe('synthetic-access')
        ->and($stored->wise_token_expires_at?->toIso8601String())
        ->toBe($lifetime === null ? null : now()->addSeconds((int) $lifetime)->toIso8601String());
    Http::assertSentCount(1);
})->with([[null], ['600']]);

it('consumes the mocked grant but does not create a connection for an invalid success reply', function (array $payload): void {
    $this->getJson('/api/wise/authorize')->assertOk();
    $grant = Cache::get('wise_oauth_state:'.$this->wiseGrantOwner->id);
    Http::fake(['*/oauth/v2/token' => Http::response($payload)]);
    $this->postJson('/api/wise/callback', ['code' => 'synthetic-code', 'state' => $grant['state']])
        ->assertStatus(500)->assertJsonPath('message', 'Failed to connect Wise account');
    expect(BankConnection::count())->toBe(0)
        ->and(Cache::get('wise_oauth_state:'.$this->wiseGrantOwner->id))->toBeNull();
    Http::assertSentCount(1);
})->with([
    'missing credential' => [['expires_in' => 3600]],
    'blank renewal' => [['access_token' => 'synthetic', 'refresh_token' => ' ']],
    'invalid lifetime' => [['access_token' => 'synthetic', 'expires_in' => true]],
    'expired on arrival' => [['access_token' => 'synthetic', 'expires_in' => 0]],
]);

it('keeps the last grant intact when refresh fails and stores the new expiry on a successful retry', function (): void {
    $connection = BankConnection::create(['team_id' => $this->wiseGrantOwner->current_team_id, 'user_id' => $this->wiseGrantOwner->id,
        'bank_id' => 'wise', 'institution_name' => 'Synthetic Wise', 'status' => 'active',
        'wise_access_token' => 'synthetic-old', 'wise_refresh_token' => 'synthetic-renew',
        'wise_token_expires_at' => now()->subMinute()]);
    $stored = $connection->fresh()->getRawOriginal();
    Http::fake(['*/oauth/v2/token' => Http::sequence()
        ->push(['access_token' => '  '])
        ->push(['access_token' => 'synthetic-new', 'expires_in' => '240'])]);
    $service = app(WiseService::class);
    expect(fn () => $service->getValidAccessToken($connection))->toThrow(Exception::class, 'invalid OAuth credentials')
        ->and($connection->fresh()->getRawOriginal())->toBe($stored)
        ->and($service->getValidAccessToken($connection->fresh()))->toBe('synthetic-new')
        ->and($connection->fresh()->wise_refresh_token)->toBe('synthetic-renew')
        ->and($connection->fresh()->wise_token_expires_at->isFuture())->toBeTrue();
    Http::assertSentCount(2);
});

it('does not query a provider when no persisted access credential is available', function (): void {
    $draft = new BankConnection(['bank_id' => 'wise']);
    expect(fn () => app(WiseService::class)->getValidAccessToken($draft))
        ->toThrow(Exception::class, 'active Wise access credential');
    Http::assertNothingSent();
});

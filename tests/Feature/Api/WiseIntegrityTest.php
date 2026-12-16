<?php

use App\Http\Controllers\Api\WiseController;
use App\Models\BankAccountBalance;
use App\Models\BankConnection;
use App\Models\BankFeedTransaction;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use App\Services\WiseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->wiseOwner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($this->wiseOwner);
    $this->wiseOwner = $this->wiseOwner->fresh();
    Sanctum::actingAs($this->wiseOwner);
    $this->wiseService = $this->mock(WiseService::class);
    $this->wiseTransfer = ['id' => 701, 'sourceValue' => '25.50', 'created' => '2026-10-07 10:47:49', 'status' => 'outgoing_payment_sent', 'details' => ['reference' => 'Synthetic supplier payment']];
});

function wiseIntegrityConnection(User $user, array $overrides = []): BankConnection
{
    return BankConnection::create(array_replace([
        'user_id' => $user->id,
        'team_id' => $user->current_team_id,
        'bank_id' => 'wise',
        'institution_name' => 'Wise',
        'status' => 'active',
        'wise_access_token' => 'synthetic-access',
    ], $overrides));
}

it('binds a single-use Wise OAuth state to the authenticated user and encrypts tokens', function (): void {
    $this->wiseService->shouldReceive('getAuthorizationUrl')->once()->with(Mockery::on(fn ($state): bool => strlen($state) === 40))->andReturn('https://sandbox.example.test/authorize');
    $this->getJson('/api/wise/authorize')->assertOk()->assertJsonPath('authorization_url', 'https://sandbox.example.test/authorize');
    $grant = Cache::get('wise_oauth_state:'.$this->wiseOwner->id);
    expect($grant['team_id'])->toBe((int) $this->wiseOwner->current_team_id);
    $state = $grant['state'];
    $this->wiseService->shouldReceive('exchangeAuthorizationCode')->once()->with('synthetic-code')->andReturn(['access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh', 'expires_in' => 3600]);
    $response = $this->postJson('/api/wise/callback', ['code' => 'synthetic-code', 'state' => $state]);
    $response->assertCreated()->assertJsonPath('connection.status', 'active');
    expect($response->getContent())->not->toContain('synthetic-access', 'synthetic-refresh');
    $connection = BankConnection::sole();
    expect($connection->team_id)->toBe($this->wiseOwner->current_team_id)
        ->and($connection->wise_access_token)->toBe('synthetic-access')
        ->and($connection->getRawOriginal('wise_access_token'))->not->toBe('synthetic-access')
        ->and($connection->wise_token_expires_at->isFuture())->toBeTrue();
    $this->postJson('/api/wise/callback', ['code' => 'synthetic-code', 'state' => $state])->assertUnprocessable();
    expect(BankConnection::count())->toBe(1);
});

it('rejects missing codes, malformed OAuth inputs and another users state before token exchange', function (): void {
    $this->wiseService->shouldNotReceive('exchangeAuthorizationCode');
    $this->postJson('/api/wise/callback', [])->assertStatus(400);
    $this->postJson('/api/wise/callback', ['code' => ['invalid'], 'state' => 'state'])->assertUnprocessable();
    $this->postJson('/api/wise/callback', ['code' => 'code', 'state' => ['invalid']])->assertUnprocessable();
    $grant = ['state' => 'owned-state', 'team_id' => (int) $this->wiseOwner->current_team_id];
    Cache::put('wise_oauth_state:'.$this->wiseOwner->id, $grant);
    $other = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($other);
    Sanctum::actingAs($other->fresh());
    $this->postJson('/api/wise/callback', ['code' => 'code', 'state' => 'owned-state'])->assertUnprocessable();
    expect(Cache::get('wise_oauth_state:'.$this->wiseOwner->id))->toBe($grant)->and(BankConnection::count())->toBe(0);
});

it('rolls a failed Wise token exchange back without exposing provider secrets', function (): void {
    Cache::put('wise_oauth_state:'.$this->wiseOwner->id, ['state' => 'state', 'team_id' => (int) $this->wiseOwner->current_team_id]);
    $this->wiseService->shouldReceive('exchangeAuthorizationCode')->once()->andThrow(new RuntimeException('private-provider-token'));
    Log::spy();
    $response = $this->postJson('/api/wise/callback', ['code' => 'code', 'state' => 'state']);
    $response->assertStatus(500)->assertJsonPath('message', 'Failed to connect Wise account');
    expect($response->getContent())->not->toContain('private-provider-token');
    expect(BankConnection::count())->toBe(0);
    Log::shouldHaveReceived('error')->once()->with('Failed to store Wise connection', ['user_id' => $this->wiseOwner->id, 'exception_class' => RuntimeException::class]);
});

it('lists only owned Wise connections and omits every provider credential from serialization', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner, ['wise_refresh_token' => 'synthetic-refresh', 'revolut_access_token' => 'synthetic-revolut', 'revolut_refresh_token' => 'synthetic-revolut-refresh', 'plaid_access_token' => 'synthetic-plaid', 'credentials' => ['secret' => 'synthetic-secret']]);
    wiseIntegrityConnection($this->wiseOwner, ['bank_id' => 'revolut']);
    $other = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($other);
    wiseIntegrityConnection($other->fresh());
    $this->getJson('/api/wise/connections')->assertOk()->assertJsonCount(1, 'connections')->assertJsonPath('connections.0.id', $connection->id);
    foreach (['credentials', 'plaid_access_token', 'wise_access_token', 'wise_refresh_token', 'revolut_access_token', 'revolut_refresh_token'] as $secret) {
        expect($connection->toArray())->not->toHaveKey($secret);
    }
    expect($connection->wise_access_token)->toBe('synthetic-access');
});

it('denies Wise access to foreign company and wrong-provider connections', function (string $verb, string $suffix, string $boundary): void {
    $user = $this->wiseOwner;
    if ($boundary === 'company') {
        $user = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($user);
        $user = $user->fresh();
    }
    $connection = wiseIntegrityConnection($user, $boundary === 'provider' ? ['bank_id' => 'revolut'] : []);
    $this->wiseService->shouldNotReceive('getProfiles');
    $this->{$verb.'Json'}('/api/wise/connections/'.$connection->id.$suffix)->assertForbidden();
    expect($connection->fresh()->status)->toBe('active')->and(Transaction::count())->toBe(0)->and(BankAccountBalance::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['get', '/accounts', 'company'], ['post', '/sync', 'company'], ['delete', '', 'company'],
    ['get', '/accounts', 'provider'], ['post', '/sync', 'provider'], ['delete', '', 'provider'],
]);

it('rejects inactive Wise connections before calling the provider', function (string $verb, string $suffix): void {
    $connection = wiseIntegrityConnection($this->wiseOwner, ['status' => 'disconnected']);
    $this->wiseService->shouldNotReceive('getProfiles');
    $this->{$verb.'Json'}('/api/wise/connections/'.$connection->id.$suffix)->assertStatus(400);
    Http::assertNothingSent();
})->with([['get', '/accounts'], ['post', '/sync']]);

it('refreshes owned Wise balance snapshots idempotently without creating ledger transactions', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10, 'type' => 'business']]);
    $this->wiseService->shouldReceive('getBalances')->twice()->with(Mockery::type(BankConnection::class), 10)->andReturn([['id' => 21, 'currency' => 'GBP', 'amount' => ['value' => '1250.25']], ['currency' => 'EUR', 'amount' => ['value' => '40.00']]]);
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $this->getJson('/api/wise/connections/'.$connection->id.'/accounts')->assertOk()->assertJsonCount(2, 'accounts')->assertJsonPath('accounts.0.current_balance', '1250.25');
    }
    expect(BankAccountBalance::count())->toBe(2)->and(Transaction::count())->toBe(0);
    $balance = BankAccountBalance::where('plaid_account_id', 'wise_10_21')->sole();
    expect($balance->available_balance)->toBe('1250.25')->and($balance->bankConnection->id)->toBe($connection->id);
});

it('rolls partial Wise balance imports back when a later profile fails', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn([['id' => 10], ['id' => 11]]);
    $this->wiseService->shouldReceive('getBalances')->with(Mockery::type(BankConnection::class), 10)->andReturn([['id' => 21, 'currency' => 'GBP', 'amount' => ['value' => '50.00']]]);
    $this->wiseService->shouldReceive('getBalances')->with(Mockery::type(BankConnection::class), 11)->andThrow(new RuntimeException('private-provider-token'));
    $response = $this->getJson('/api/wise/connections/'.$connection->id.'/accounts');
    $response->assertStatus(500)->assertJsonPath('message', 'Failed to get accounts');
    expect($response->getContent())->not->toContain('private-provider-token');
    expect(BankAccountBalance::count())->toBe(0);
});

it('maps Wise transfer lifecycle honestly and keeps repeat imports idempotent', function (string $status, string $expected): void {
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00']);
    $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10]]);
    $this->travelTo(new DateTimeImmutable('2026-10-08T12:00:00Z'));
    $row = array_replace($this->wiseTransfer, ['status' => $status]);
    $this->wiseService->shouldReceive('getTransfers')->once()->ordered()
        ->with(Mockery::type(BankConnection::class), 10, Mockery::on(fn ($date): bool => str_starts_with($date, '2026-10-01')))->andReturn([$row]);
    $this->wiseService->shouldReceive('getTransfers')->once()->ordered()
        ->with(Mockery::type(BankConnection::class), 10, Mockery::on(fn ($date): bool => str_starts_with($date, '2026-10-08')))->andReturn([$row]);
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $this->postJson('/api/wise/connections/'.$connection->id.'/sync')->assertOk()->assertJsonPath('summary.total_processed', 1);
    }
    $transaction = Transaction::sole();
    expect($transaction->amount)->toBe('25.50')->and($transaction->transaction_date->toDateString())->toBe('2026-10-07')
        ->and($transaction->team_id)->toBe($this->wiseOwner->current_team_id)
        ->and($transaction->description)->toBe('Synthetic supplier payment')
        ->and($transaction->status)->toBe($expected)->and($transaction->reconciled)->toBeFalse();
    $feed = BankFeedTransaction::sole();
    expect($feed->transaction_id)->toBe($transaction->getKey())->and($feed->transaction->getKey())->toBe($transaction->getKey())->and($feed->bankConnection->id)->toBe($connection->id)->and($feed->raw_data['id'])->toBe(701);
})->with([
    ['incoming_payment_waiting', 'pending'], ['incoming_payment_initiated', 'pending'], ['processing', 'pending'],
    ['funds_converted', 'pending'], ['outgoing_payment_sent', 'posted'], ['cancelled', 'cancelled'],
    ['bounced_back', 'failed'], ['funds_refunded', 'failed'], ['charged_back', 'failed'], ['unknown', 'pending'],
]);

it('rejects invalid Wise transfer data atomically instead of inventing dates or rounding cents', function (array $invalid): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn([['id' => 10]]);
    $this->wiseService->shouldReceive('getTransfers')->once()->andReturn([$this->wiseTransfer, array_replace($this->wiseTransfer, ['id' => 702], $invalid)]);
    $this->postJson('/api/wise/connections/'.$connection->id.'/sync')->assertStatus(500);
    expect(Transaction::count())->toBe(0)->and(BankFeedTransaction::count())->toBe(0);
})->with([
    [['id' => '']], [['created' => null]], [['created' => '2026-02-30 10:47:49']], [['created' => 'tomorrow']],
    [['created' => '2026-10-07 24:47:49']],
    [['sourceValue' => null]], [['sourceValue' => '-25.50']], [['sourceValue' => '25.501']], [['sourceValue' => '1e2']], [['sourceValue' => '10000000000.00']],
]);

it('requires review before changing a reconciled Wise transfer and preserves its original amount', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->times(3)->andReturn([['id' => 10]]);
    $this->wiseService->shouldReceive('getTransfers')->times(3)->andReturn([$this->wiseTransfer], [$this->wiseTransfer], [array_replace($this->wiseTransfer, ['sourceValue' => '30.00'])]);
    $url = '/api/wise/connections/'.$connection->id.'/sync';
    $this->postJson($url)->assertOk();
    Transaction::sole()->update(['reconciled' => true]);
    $this->postJson($url)->assertOk();
    $this->postJson($url)->assertStatus(500);
    expect(Transaction::sole()->amount)->toBe('25.50')->and(Transaction::sole()->reconciled)->toBeTrue();
    expect(BankFeedTransaction::sole()->raw_data['sourceValue'])->toBe('25.50');
});

it('does not overwrite a transfer identity assigned to another bank connection', function (): void {
    $first = wiseIntegrityConnection($this->wiseOwner);
    $second = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10]]);
    $this->wiseService->shouldReceive('getTransfers')->twice()->andReturn([$this->wiseTransfer]);
    $this->postJson('/api/wise/connections/'.$first->id.'/sync')->assertOk();
    $this->postJson('/api/wise/connections/'.$second->id.'/sync')->assertStatus(500);
    expect(Transaction::sole()->bank_connection_id)->toBe($first->id)->and(BankFeedTransaction::count())->toBe(1);
});

it('disconnects only the owned Wise connection without mutating its imported records', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->deleteJson('/api/wise/connections/'.$connection->id)->assertOk();
    expect($connection->fresh()->status)->toBe('disconnected')->and(BankConnection::count())->toBe(1);
    Http::assertNothingSent();
});

it('rejects unsigned Wise webhooks before recording provider events', function (): void {
    $this->wiseService->shouldReceive('verifyWebhookSignature')->once()->andReturnFalse();
    Log::spy();
    $this->postJson('/api/webhooks/wise', ['event_type' => 'transfers#state-change'])->assertUnauthorized();
    Log::shouldNotHaveReceived('info');
    expect(Transaction::count())->toBe(0);
});

it('rejects Wise webhooks cleanly when no public key or provider credentials are configured', function (): void {
    app()->forgetInstance(WiseService::class);
    config()->set('services.wise.webhook_public_key', null);
    config()->set('services.wise.client_id', null);
    config()->set('services.wise.client_secret', null);
    $this->postJson('/api/webhooks/wise', ['event_type' => 'transfers#state-change'])->assertUnauthorized();
    expect(Transaction::count())->toBe(0);
    Http::assertNothingSent();
});

it('records signed Wise notifications without pretending to update the ledger', function (string $event, string $message): void {
    $this->wiseService->shouldReceive('verifyWebhookSignature')->once()->andReturnTrue();
    Log::spy();
    $this->postJson('/api/webhooks/wise', ['event_type' => $event, 'data' => ['resource' => ['id' => 701], 'current_state' => 'processing', 'currency' => 'GBP']], ['X-Signature-SHA256' => 'synthetic-signature'])->assertOk();
    Log::shouldHaveReceived('info')->with($message, Mockery::type('array'))->once();
    expect(Transaction::count())->toBe(0)->and(BankFeedTransaction::count())->toBe(0);
})->with([
    ['transfers#state-change', 'Wise transfer state changed'], ['transfers#active-cases', 'Wise transfer has active case'],
    ['balances#credit', 'Wise balance credited'], ['balances#update', 'Wise balance updated'], ['future-event', 'Unhandled Wise webhook event'],
]);

it('reports a Wise authorization outage without returning or logging the provider exception message', function (): void {
    $this->wiseService->shouldReceive('getAuthorizationUrl')->once()->andThrow(new RuntimeException('synthetic-provider-internal-detail'));
    Log::spy();
    $response = $this->getJson('/api/wise/authorize')
        ->assertStatus(500)->assertJsonPath('success', false)->assertJsonPath('message', 'Failed to generate authorization URL');
    expect($response->getContent())->not->toContain('synthetic-provider-internal-detail');
    Log::shouldHaveReceived('error')->once()->with('Failed to generate Wise authorization URL', [
        'user_id' => $this->wiseOwner->id,
        'exception_class' => RuntimeException::class,
    ]);
    expect(BankConnection::count())->toBe(0)->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
});

it('requires a new Wise authorization after the account owner switches workspaces', function (): void {
    $this->wiseService->shouldReceive('getAuthorizationUrl')->once()->andReturn('https://sandbox.example.test/authorize');
    $this->wiseService->shouldNotReceive('exchangeAuthorizationCode');
    $this->getJson('/api/wise/authorize')->assertOk();
    $grant = Cache::get('wise_oauth_state:'.$this->wiseOwner->id);
    $second = Team::forceCreate(['user_id' => $this->wiseOwner->id, 'name' => 'Synthetic second workspace', 'personal_team' => false]);
    expect($this->wiseOwner->switchTeam($second))->toBeTrue();
    $this->postJson('/api/wise/callback', ['code' => 'synthetic-code', 'state' => $grant['state']])->assertUnprocessable();
    expect(BankConnection::count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves Wise read summaries for viewers without allowing account refresh or other changes', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $team = Team::findOrFail($this->wiseOwner->current_team_id);
    $viewer = User::factory()->create(['current_team_id' => $team->id]);
    $team->users()->attach($viewer, ['role' => 'viewer']);
    Sanctum::actingAs($viewer);
    $this->wiseService->shouldNotReceive('getProfiles');
    $this->wiseService->shouldNotReceive('getAuthorizationUrl');

    $this->getJson('/api/wise/connections')->assertOk()->assertJsonPath('connections.0.id', $connection->id);
    $this->getJson('/api/wise/authorize')->assertForbidden();
    $this->getJson('/api/wise/connections/'.$connection->id.'/accounts')->assertForbidden();
    $this->postJson('/api/wise/connections/'.$connection->id.'/sync')->assertForbidden();
    $this->deleteJson('/api/wise/connections/'.$connection->id)->assertForbidden();
    expect($connection->fresh()->status)->toBe('active')->and(Transaction::count())->toBe(0)
        ->and(BankAccountBalance::count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves the last verified Wise snapshot when a refreshed balance row is malformed or repeated', function (array $second): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10, 'type' => 'business']]);
    $first = ['id' => 21, 'currency' => 'GBP', 'amount' => ['value' => '-19.78', 'currency' => 'GBP']];
    $updated = [...$first, 'amount' => ['value' => '25.50', 'currency' => 'GBP']];
    $this->wiseService->shouldReceive('getBalances')->twice()->andReturn([$first], [$updated, $second]);
    $url = '/api/wise/connections/'.$connection->id.'/accounts';

    $this->getJson($url)->assertOk()->assertJsonPath('accounts.0.current_balance', '-19.78');
    $this->getJson($url)->assertStatus(500)->assertJsonPath('message', 'Failed to get accounts');
    expect(BankAccountBalance::sole()->current_balance)->toBe('-19.78')
        ->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'fractional cents' => [['id' => 22, 'currency' => 'GBP', 'amount' => ['value' => '1.001']]],
    'missing amount' => [['id' => 22, 'currency' => 'GBP']],
    'amount in a different currency' => [['id' => 22, 'currency' => 'GBP', 'amount' => ['value' => '1.00', 'currency' => 'EUR']]],
    'invalid balance identity' => [['id' => 'not-recorded', 'currency' => 'GBP', 'amount' => ['value' => '1.00']]],
    'duplicate balance identity' => [['id' => 21, 'currency' => 'GBP', 'amount' => ['value' => '1.00']]],
]);

it('does not request account balances for an invalid Wise profile enumeration', function (array $profiles): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn($profiles);
    $this->wiseService->shouldNotReceive('getBalances');
    $this->getJson('/api/wise/connections/'.$connection->id.'/accounts')->assertStatus(500);
    expect(BankAccountBalance::count())->toBe(0)->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'not a list' => [['unexpected' => ['id' => 10]]],
    'not a profile record' => [['invalid profile']],
    'missing identity' => [[['type' => 'business']]],
    'invalid type' => [[['id' => 10, 'type' => 'unknown']]],
]);

it('rolls back the Wise snapshot when a provider response repeats the same profile', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn([['id' => 10], ['id' => 10]]);
    $this->wiseService->shouldReceive('getBalances')->once()->andReturn([['id' => 20, 'currency' => 'GBP', 'amount' => ['value' => '8.25']]]);
    $this->getJson('/api/wise/connections/'.$connection->id.'/accounts')->assertStatus(500);
    expect(BankAccountBalance::count())->toBe(0)->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
});

it('never reports a Wise disconnect as complete when persisting it fails, and safely retries locally', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $saved = $connection->fresh()->getRawOriginal();
    $refuse = true;
    Event::listen('eloquent.saving: '.BankConnection::class, function (BankConnection $row) use ($connection, &$refuse): ?bool {
        return $refuse && $row->id === $connection->id && $row->isDirty('status') && $row->status === 'disconnected' ? false : null;
    });
    $url = '/api/wise/connections/'.$connection->id;
    $this->deleteJson($url)->assertStatus(500)->assertJsonPath('message', 'Failed to remove connection');
    expect($connection->fresh()->getRawOriginal())->toBe($saved)
        ->and(Transaction::count())->toBe(0);
    $refuse = false;
    $this->deleteJson($url)->assertOk();
    $disconnected = $connection->fresh()->getRawOriginal();
    $this->travel(1)->minute();
    $this->deleteJson($url)->assertOk();
    expect($connection->fresh()->status)->toBe('disconnected')
        ->and($connection->fresh()->getRawOriginal())->toBe($disconnected);
    Http::assertNothingSent();
});

it('treats an unexpected Wise balance envelope or scalar row as unavailable, not a zero balance', function (array $response): void {
    $connection = wiseIntegrityConnection($this->wiseOwner);
    $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10, 'type' => 'business']]);
    $this->wiseService->shouldReceive('getBalances')->twice()
        ->andReturn([['id' => 21, 'currency' => 'GBP', 'amount' => ['value' => '18.20']]], $response);
    $url = '/api/wise/connections/'.$connection->id.'/accounts';
    $this->getJson($url)->assertOk()->assertJsonPath('accounts.0.current_balance', '18.20');
    $this->getJson($url)->assertStatus(500)->assertJsonPath('message', 'Failed to get accounts');
    expect(BankAccountBalance::sole()->current_balance)->toBe('18.20')
        ->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'record envelope' => [['balances' => []]],
    'non-record account' => [['missing account details']],
]);

it('keeps the last verified checkpoint and rolls earlier profile writes back if later evidence is incomplete', function (string $state): void {
    $this->travelTo(new DateTimeImmutable('2026-10-08T12:00:00Z'));
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00']);
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn([['id' => 10], ['id' => 11]]);
    $good = [$this->wiseTransfer];
    $bad = $state === 'bounded page'
        ? array_fill(0, WiseService::DEFAULT_TRANSFER_LIMIT, $this->wiseTransfer)
        : ['non-record'];
    $this->wiseService->shouldReceive('getTransfers')->twice()->andReturn($good, $bad);

    $this->postJson('/api/wise/connections/'.$connection->id.'/sync')->assertStatus(500)->assertJsonPath('message', 'Failed to sync transactions');
    expect($connection->fresh()->last_synced_at->toDateString())->toBe('2026-10-01')
        ->and(Transaction::count())->toBe(0)
        ->and(BankFeedTransaction::count())->toBe(0);
    Http::assertNothingSent();
})->with(['bounded page', 'missing record']);

it('updates the sync checkpoint only after a complete import and never after a failed checkpoint write', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-10-08T12:00:00Z'));
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00']);
    $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10]]);
    $this->wiseService->shouldReceive('getTransfers')->twice()->andReturn([$this->wiseTransfer]);
    $reject = true;
    Event::listen('eloquent.saving: '.BankConnection::class, function (BankConnection $candidate) use (&$reject): ?bool {
        return $reject && $candidate->isDirty('last_synced_at') ? false : null;
    });

    $url = '/api/wise/connections/'.$connection->id.'/sync';
    $this->postJson($url)->assertStatus(500);
    expect($connection->fresh()->last_synced_at->toDateString())->toBe('2026-10-01')->and(Transaction::count())->toBe(0);
    $reject = false;
    $this->postJson($url)->assertOk()->assertJsonPath('summary.total_processed', 1);
    expect($connection->fresh()->last_synced_at->toIso8601String())->toBe('2026-10-08T12:00:00+00:00')
        ->and(Transaction::count())->toBe(1)->and(BankFeedTransaction::count())->toBe(1);
    Http::assertNothingSent();
});

it('does not advance the Wise transfer cursor when there is no verified list of profiles', function (array $profiles): void {
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00']);
    $before = $connection->fresh()->getRawOriginal();
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn($profiles);
    $this->wiseService->shouldNotReceive('getTransfers');

    $this->postJson('/api/wise/connections/'.$connection->id.'/sync')
        ->assertStatus(500)->assertJsonPath('message', 'Failed to sync transactions');
    expect($connection->fresh()->getRawOriginal())->toBe($before)
        ->and(Transaction::count())->toBe(0)
        ->and(BankFeedTransaction::count())->toBe(0);
    Http::assertNothingSent();
})->with([[[]], [['profiles' => []]]]);

it('retains earlier Wise evidence and the verified checkpoint when local transfer or bank-feed persistence is declined', function (string $refused): void {
    $this->travelTo(new DateTimeImmutable('2026-10-08T12:00:00Z'));
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00']);
    $url = '/api/wise/connections/'.$connection->id.'/sync';
    $existing = $refused === 'existing transfer';
    $row = array_replace($this->wiseTransfer, ['sourceValue' => '33.50']);
    if ($existing) {
        $this->wiseService->shouldReceive('getProfiles')->twice()->andReturn([['id' => 10]]);
        $this->wiseService->shouldReceive('getTransfers')->twice()->andReturn([$this->wiseTransfer], [$row]);
        $this->postJson($url)->assertOk();
        $this->travelTo(new DateTimeImmutable('2026-10-09T12:00:00Z'));
        Transaction::updating(static fn (): bool => false);
    } else {
        $this->wiseService->shouldReceive('getProfiles')->once()->andReturn([['id' => 10]]);
        $this->wiseService->shouldReceive('getTransfers')->once()->andReturn([$row]);
        match ($refused) {
            'new transfer' => Transaction::creating(static fn (): bool => false),
            'bank feed' => BankFeedTransaction::creating(static fn (): bool => false),
        };
    }
    $snapshot = fn (): array => [
        $connection->fresh()->getRawOriginal(),
        Transaction::query()->orderBy('transaction_id')->get()->map->getRawOriginal()->all(),
        BankFeedTransaction::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
    ];
    $before = $snapshot();
    $this->postJson($url)->assertStatus(500)->assertJsonPath('message', 'Failed to sync transactions');
    expect($snapshot())->toBe($before)->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with(['new transfer', 'existing transfer', 'bank feed']);

it('does not report a successful Wise list or echo private synthetic storage diagnostics when the list is unavailable', function (): void {
    wiseIntegrityConnection($this->wiseOwner);
    Log::spy();
    $dispatcher = BankConnection::getEventDispatcher();
    BankConnection::setEventDispatcher(clone $dispatcher);
    try {
        BankConnection::retrieved(static fn () => throw new RuntimeException('Private synthetic storage diagnostics'));
        $this->getJson('/api/wise/connections')->assertStatus(500)->assertExactJson([
            'success' => false, 'message' => 'Failed to retrieve connections',
        ]);
    } finally {
        BankConnection::setEventDispatcher($dispatcher);
    }
    Log::shouldHaveReceived('error')->once()->with('Failed to list Wise connections', [
        'user_id' => $this->wiseOwner->id, 'exception_class' => RuntimeException::class,
    ]);
    Http::assertNothingSent();
});

it('retains a valid synthetic Wise link with an unspecified grant expiry without inventing a date', function (): void {
    Cache::put('wise_oauth_state:'.$this->wiseOwner->id, ['state' => 'synthetic-auth-state', 'team_id' => (int) $this->wiseOwner->current_team_id]);
    $this->wiseService->shouldReceive('exchangeAuthorizationCode')->once()->with('synthetic-authorization')
        ->andReturn(['access_token' => 'synthetic-read-grant']);
    $this->postJson('/api/wise/callback', ['code' => 'synthetic-authorization', 'state' => 'synthetic-auth-state'])
        ->assertCreated()->assertJsonPath('connection.status', 'active');
    expect(BankConnection::sole()->wise_token_expires_at)->toBeNull();
    Http::assertNothingSent();
});

it('does not claim a synthetic Wise connection when the provider evidence or persisted link is unavailable', function (array $tokens, bool $declineLocalSave): void {
    Cache::put('wise_oauth_state:'.$this->wiseOwner->id, ['state' => 'synthetic-auth-state', 'team_id' => (int) $this->wiseOwner->current_team_id]);
    $this->wiseService->shouldReceive('exchangeAuthorizationCode')->once()->andReturn($tokens);
    if ($declineLocalSave) {
        BankConnection::creating(static fn (): bool => false);
    }

    $this->postJson('/api/wise/callback', ['code' => 'synthetic-authorization', 'state' => 'synthetic-auth-state'])
        ->assertStatus(500)->assertExactJson(['success' => false, 'message' => 'Failed to connect Wise account']);
    expect(BankConnection::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    [['access_token' => ''], false],
    [['access_token' => 'synthetic-read-grant', 'expires_in' => -60], false],
    [['access_token' => 'synthetic-read-grant'], true],
]);

it('does not advance local sync or keep a partial import when the provider repeats the same profile in a snapshot', function (): void {
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00']);
    $before = $connection->fresh()->getRawOriginal();
    $this->wiseService->shouldReceive('getProfiles')->once()->andReturn([['id' => 71], ['id' => 71]]);
    $this->wiseService->shouldReceive('getTransfers')->once()->withArgs(static fn ($record, $id, $since): bool => (int) $id === 71 && str_starts_with($since, '2026-10-01'))->andReturn([$this->wiseTransfer]);

    $this->postJson('/api/wise/connections/'.$connection->getKey().'/sync')
        ->assertStatus(500)->assertJsonPath('message', 'Failed to sync transactions');

    expect($connection->fresh()->getRawOriginal())->toBe($before)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(BankFeedTransaction::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('rechecks provider and active status on the locked connection before requesting a transfer snapshot', function (string $change, int $status): void {
    $connection = wiseIntegrityConnection($this->wiseOwner, ['last_synced_at' => '2026-10-01 00:00:00'])->refresh();
    $before = $connection->getRawOriginal();
    $this->wiseService->shouldNotReceive('getProfiles');
    $this->wiseService->shouldNotReceive('getTransfers');
    $events = BankConnection::getEventDispatcher();
    BankConnection::setEventDispatcher(clone $events);
    try {
        BankConnection::retrieved(static function (BankConnection $locked) use ($change): void {
            if ($change === 'no longer Wise') {
                $locked->bank_id = 'revolut';
            } else {
                $locked->status = 'inactive';
            }
        });
        // Supply the earlier read at the controller boundary, then let the
        // production flow fetch its own locked record. No actual sync occurs.
        $response = app(WiseController::class)
            ->syncTransactions(Request::create('/synthetic/wisesync', 'POST'), $connection);
        expect($response->getStatusCode())->toBe($status)
            ->and($response->getData(true)['success'])->toBeFalse();
    } finally {
        BankConnection::setEventDispatcher($events);
    }
    expect($connection->fresh()->getRawOriginal())->toBe($before)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(BankFeedTransaction::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([['no longer Wise', 403], ['no longer active', 500]]);

<?php

namespace Tests\Feature\Api;

use App\Models\BankConnection;
use App\Models\Currency;
use App\Models\Team;
use App\Models\User;
use App\Services\PlaidService;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlaidControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($this->user);
        $this->user = $this->user->fresh();
    }

    public function test_create_link_token_returns_successful_response(): void
    {
        Http::fake([
            'sandbox.plaid.com/link/token/create' => Http::response([
                'link_token' => 'link-sandbox-test-token',
                'expiration' => '2026-02-15T00:00:00Z',
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/create-link-token', [
                'language' => 'en',
            ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'link_token',
                'expiration',
            ])
            ->assertJson([
                'success' => true,
            ]);
    }

    public function test_create_link_token_handles_plaid_error(): void
    {
        Http::fake([
            'sandbox.plaid.com/link/token/create' => Http::response([
                'error_code' => 'INVALID_REQUEST',
                'error_message' => 'Invalid credentials',
            ], 400),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/create-link-token');

        $response->assertStatus(500)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_store_connection_creates_bank_connection(): void
    {
        Http::fake([
            'sandbox.plaid.com/item/public_token/exchange' => Http::response([
                'access_token' => 'access-sandbox-test-token',
                'item_id' => 'item-test-123',
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/store-connection', [
                'public_token' => 'public-sandbox-test-token',
                'institution_id' => 'ins_123',
                'institution_name' => 'Test Bank',
                'accounts' => [
                    ['id' => 'acc_123', 'name' => 'Checking'],
                ],
            ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'success',
                'message',
                'connection' => [
                    'id',
                    'institution_name',
                    'status',
                    'created_at',
                ],
            ])
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('bank_connections', [
            'user_id' => $this->user->id,
            'team_id' => $this->user->current_team_id,
            'institution_name' => 'Test Bank',
            'plaid_item_id' => 'item-test-123',
            'status' => 'active',
        ]);
    }

    public function test_store_connection_validates_required_fields(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/store-connection', [
                'public_token' => 'test-token',
                // Missing required fields
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'success',
                'message',
                'errors',
            ]);
    }

    public function test_incomplete_provider_exchange_does_not_create_a_connection(): void
    {
        Http::fake(['sandbox.plaid.com/item/public_token/exchange' => Http::response(['access_token' => 'private-provider-token'])]);

        $this->actingAs($this->user)->postJson('/api/plaid/store-connection', [
            'public_token' => 'synthetic-public-token', 'institution_id' => 'ins_123',
            'institution_name' => 'Synthetic bank', 'accounts' => [['id' => 'acc_1']],
        ])->assertStatus(500)->assertExactJson(['success' => false, 'message' => 'Failed to store connection.']);
        $this->assertDatabaseCount('bank_connections', 0);
    }

    public function test_failed_provider_disconnect_does_not_change_connection_state(): void
    {
        $connection = BankConnection::factory()->create(['bank_id' => 'plaid', 'team_id' => $this->user->current_team_id, 'status' => 'active']);
        Http::fake(['sandbox.plaid.com/item/remove' => Http::response(['error' => 'private-provider-detail'], 400)]);

        $this->actingAs($this->user)->deleteJson("/api/plaid/connections/{$connection->id}")
            ->assertStatus(500)->assertExactJson(['success' => false, 'message' => 'Failed to remove connection.']);
        $this->assertSame('active', $connection->refresh()->status);
    }

    public function test_oauth_redirect_requires_a_string_state(): void
    {
        $this->getJson('/api/plaid/oauth-redirect?oauth_state_id%5B%5D=synthetic')
            ->assertStatus(400)->assertJsonPath('success', false);
    }

    public function test_viewer_cannot_link_sync_or_disconnect_a_bank(): void
    {
        $team = $this->user->currentTeam;
        $viewer = User::factory()->create();
        $team->users()->attach($viewer->getKey(), ['role' => 'viewer']);
        $viewer->switchTeam($team);
        $connection = BankConnection::factory()->create(['team_id' => $team->getKey(), 'status' => 'active']);
        Http::preventStrayRequests();

        $this->actingAs($viewer)->postJson('/api/plaid/create-link-token')->assertForbidden();
        $this->postJson('/api/plaid/store-connection', [
            'public_token' => 'synthetic-public-token', 'institution_id' => 'ins_123',
            'institution_name' => 'Synthetic bank', 'accounts' => [['id' => 'acc_1']],
        ])->assertForbidden();
        $this->postJson("/api/plaid/connections/{$connection->id}/sync")->assertForbidden();
        $this->getJson("/api/plaid/connections/{$connection->id}/balances")->assertForbidden();
        $this->deleteJson("/api/plaid/connections/{$connection->id}")->assertForbidden();
        $this->assertSame('active', $connection->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_list_connections_returns_team_connections(): void
    {
        BankConnection::factory()->count(3)->create([
            'team_id' => $this->user->current_team_id,
        ]);

        // Create connections for another team (should not be returned)
        $otherUser = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($otherUser);
        BankConnection::factory()->count(2)->create([
            'team_id' => $otherUser->fresh()->current_team_id,
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/api/plaid/connections');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'connections')
            ->assertJsonStructure([
                'success',
                'connections' => [
                    '*' => [
                        'id',
                        'institution_name',
                        'status',
                        'created_at',
                    ],
                ],
            ]);
    }

    public function test_sync_transactions_syncs_from_plaid(): void
    {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true]);
        $connection = BankConnection::factory()->create([
            'user_id' => $this->user->id,
            'team_id' => $this->user->current_team_id,
            'bank_id' => 'ins_123',
            'plaid_institution_id' => 'ins_123',
            'plaid_access_token' => 'access-test-token',
            'status' => 'active',
        ]);

        Http::fake([
            'sandbox.plaid.com/transactions/sync' => Http::response([
                'added' => [
                    [
                        'transaction_id' => 'tx_123',
                        'iso_currency_code' => 'USD',
                        'date' => '2026-02-14',
                        'name' => 'Test Transaction',
                        'amount' => 25.50,
                        'pending' => false,
                        'category' => ['Food and Drink', 'Restaurants'],
                    ],
                ],
                'modified' => [],
                'removed' => [],
                'next_cursor' => 'cursor_123',
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson("/api/plaid/connections/{$connection->id}/sync");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'message',
                'summary' => [
                    'added',
                    'modified',
                    'removed',
                    'total_processed',
                ],
                'last_synced_at',
            ])
            ->assertJson([
                'success' => true,
                'summary' => [
                    'added' => 1,
                    'modified' => 0,
                    'removed' => 0,
                ],
            ]);

        // Verify cursor was updated
        $this->assertDatabaseHas('bank_connections', [
            'id' => $connection->id,
            'plaid_cursor' => 'cursor_123',
        ]);
    }

    public function test_sync_transactions_prevents_cross_team_access(): void
    {
        $otherUser = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($otherUser);
        $connection = BankConnection::factory()->create([
            'team_id' => $otherUser->fresh()->current_team_id,
        ]);

        $response = $this->actingAs($this->user)
            ->postJson("/api/plaid/connections/{$connection->id}/sync");

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
    }

    public function test_sync_transactions_rejects_inactive_connection(): void
    {
        $connection = BankConnection::factory()->create([
            'team_id' => $this->user->current_team_id,
            'status' => 'disconnected',
        ]);

        $response = $this->actingAs($this->user)
            ->postJson("/api/plaid/connections/{$connection->id}/sync");

        $response->assertStatus(400)
            ->assertJson([
                'success' => false,
                'message' => 'Connection is not active',
            ]);
    }

    public function test_remove_connection_disconnects_bank(): void
    {
        $connection = BankConnection::factory()->create([
            'bank_id' => 'plaid',
            'team_id' => $this->user->current_team_id,
            'plaid_access_token' => 'access-test-token',
            'status' => 'active',
        ]);

        Http::fake([
            'sandbox.plaid.com/item/remove' => Http::response([
                'removed' => true,
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->deleteJson("/api/plaid/connections/{$connection->id}");

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Bank connection removed successfully',
            ]);

        $this->assertDatabaseHas('bank_connections', [
            'id' => $connection->id,
            'status' => 'disconnected', 'plaid_access_token' => null, 'plaid_item_id' => null,
            'plaid_institution_id' => null, 'plaid_cursor' => null,
        ]);
    }

    public function test_remove_connection_prevents_cross_team_access(): void
    {
        $otherUser = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($otherUser);
        $connection = BankConnection::factory()->create([
            'team_id' => $otherUser->fresh()->current_team_id,
        ]);

        $response = $this->actingAs($this->user)
            ->deleteJson("/api/plaid/connections/{$connection->id}");

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $response = $this->postJson('/api/plaid/create-link-token');
        $response->assertStatus(401);

        $response = $this->getJson('/api/plaid/connections');
        $response->assertStatus(401);
    }

    public function test_create_link_token_includes_oauth_redirect_uri_when_configured(): void
    {
        config(['services.plaid.oauth_redirect_uri' => 'https://example.com/api/plaid/oauth-redirect']);

        Http::fake([
            'sandbox.plaid.com/link/token/create' => Http::response([
                'link_token' => 'link-sandbox-oauth-token',
                'expiration' => '2026-02-15T00:00:00Z',
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/create-link-token', [
                'language' => 'en',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        // Verify the HTTP request included redirect_uri
        Http::assertSent(function ($request): bool {
            $data = json_decode((string) $request->body(), true);

            return isset($data['redirect_uri']) &&
                   $data['redirect_uri'] === 'https://example.com/api/plaid/oauth-redirect';
        });
    }

    public function test_create_link_token_supports_update_mode_for_reauthentication(): void
    {
        $connection = BankConnection::factory()->create([
            'bank_id' => 'plaid',
            'team_id' => $this->user->current_team_id,
            'plaid_access_token' => 'access-test-token',
            'status' => 'requires_reauth',
        ]);

        Http::fake([
            'sandbox.plaid.com/link/token/create' => Http::response([
                'link_token' => 'link-sandbox-update-token',
                'expiration' => '2026-02-15T00:00:00Z',
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/create-link-token', [
                'language' => 'en',
                'connection_id' => $connection->id,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        // Verify the HTTP request included access_token for update mode
        Http::assertSent(function ($request): bool {
            $data = json_decode((string) $request->body(), true);

            return isset($data['access_token']) &&
                   $data['access_token'] === 'access-test-token';
        });
    }

    public function test_create_link_token_update_mode_rejects_cross_team_connection(): void
    {
        $otherUser = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($otherUser);
        $connection = BankConnection::factory()->create([
            'team_id' => $otherUser->fresh()->current_team_id,
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/plaid/create-link-token', [
                'connection_id' => $connection->id,
            ]);

        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'message' => 'Connection not found or unauthorized',
            ]);
    }

    public function test_oauth_redirect_endpoint_handles_valid_state(): void
    {
        $response = $this->getJson('/api/plaid/oauth-redirect?oauth_state_id=test-oauth-state-123');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'OAuth redirect received successfully',
                'oauth_state_id' => 'test-oauth-state-123',
            ]);
    }

    public function test_oauth_redirect_endpoint_requires_state_id(): void
    {
        $response = $this->getJson('/api/plaid/oauth-redirect');

        $response->assertStatus(400)
            ->assertJson([
                'success' => false,
                'message' => 'Missing OAuth state ID',
            ]);
    }

    public function test_oauth_status_page_does_not_link_an_account_for_a_blank_redirect_state(): void
    {
        Http::preventStrayRequests();
        $this->getJson('/api/plaid/oauth-redirect?oauth_state_id=%20%20')
            ->assertStatus(400)->assertJsonPath('success', false);
        $this->assertDatabaseCount('bank_connections', 0);
        Http::assertNothingSent();
    }

    public function test_recheck_blocks_expired_accounting_membership_before_provider_activity(): void
    {
        $team = Team::findOrFail($this->user->current_team_id);
        $member = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($member, ['role' => 'accountant', 'effective_until' => now()]);
        Http::fake();
        $this->actingAs($member)->postJson('/api/plaid/create-link-token')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_demo_disables_provider_linking_balance_refresh_and_disconnect(): void
    {
        config(['finance-suite.demo' => true]);
        Http::fake();
        $this->actingAs($this->user)->postJson('/api/plaid/create-link-token')->assertStatus(409);
        $this->postJson('/api/plaid/store-connection')->assertStatus(409);
        $connection = BankConnection::factory()->create(['bank_id' => 'plaid', 'team_id' => $this->user->current_team_id]);
        $this->getJson("/api/plaid/connections/{$connection->id}/balances")->assertStatus(409);
        $this->deleteJson("/api/plaid/connections/{$connection->id}")->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_unconfirmed_provider_removal_retains_local_connection_evidence(): void
    {
        $connection = BankConnection::factory()->create(['bank_id' => 'plaid', 'team_id' => $this->user->current_team_id,
            'status' => 'active', 'plaid_access_token' => 'synthetic-retained-token', 'plaid_cursor' => 'synthetic-cursor']);
        $before = $connection->fresh()->getRawOriginal();
        $service = $this->mock(PlaidService::class);
        $service->shouldReceive('removeItem')->once()->with('synthetic-retained-token')->andReturn(false);
        Http::preventStrayRequests();

        $this->actingAs($this->user)->deleteJson("/api/plaid/connections/{$connection->id}")
            ->assertStatus(500)->assertJsonPath('message', 'Failed to remove connection.');
        $this->assertSame($before, $connection->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_an_ordinary_manual_connection_is_not_offered_for_plaid_reauthorization_or_balance_fetch(): void
    {
        $connection = BankConnection::factory()->create(['bank_id' => 'manual-clearing-bank',
            'team_id' => $this->user->current_team_id, 'status' => 'active', 'plaid_access_token' => null, 'plaid_item_id' => null]);
        Http::fake();
        $this->actingAs($this->user)->postJson('/api/plaid/create-link-token', ['connection_id' => $connection->id])->assertNotFound();
        $this->getJson("/api/plaid/connections/{$connection->id}/balances")->assertNotFound();
        $this->deleteJson("/api/plaid/connections/{$connection->id}")->assertNotFound();
        Http::assertNothingSent();
    }
}

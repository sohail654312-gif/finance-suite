<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Bill;
use App\Models\QboConnection;
use App\Models\User;
use App\Models\Vendor;
use App\Services\QuickBooksService;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QboAccountBillSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($this->user);
        $this->user = $this->user->fresh();

        config()->set('services.qbo', [
            'client_id' => 'test_client_id',
            'client_secret' => 'test_client_secret',
            'environment' => 'sandbox',
            'redirect_uri' => 'https://app.test/api/qbo/callback',
            'authorization_url' => 'https://appcenter.intuit.com/connect/oauth2',
            'token_url' => 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer',
            'api_base_url' => 'https://sandbox-quickbooks.api.intuit.com',
            'webhook_verifier_token' => 'test_verifier',
        ]);
    }

    private function connection(): QboConnection
    {
        return QboConnection::create([
            'user_id' => $this->user->id,
            'team_id' => $this->user->current_team_id,
            'realm_id' => '4620816365',
            'access_token' => 'access-test-token',
            'refresh_token' => 'refresh-test-token',
            'token_expires_at' => now()->addHour(),
            'status' => 'active',
        ]);
    }

    private function service(): QuickBooksService
    {
        return app(QuickBooksService::class);
    }

    public function test_push_account_stores_remote_id(): void
    {
        Http::fake(['*/v3/company/*/account*' => Http::response(['Account' => ['Id' => '55', 'SyncToken' => '0']], 200)]);

        $account = Account::factory()->create(['account_type' => 'revenue', 'normal_balance' => 'credit']);

        $this->service()->pushAccount($account, $this->connection());

        $this->assertSame('55', $account->fresh()->qbo_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v3/company/4620816365/account') && $r->method() === 'POST');
    }

    public function test_pull_accounts_creates_local_accounts(): void
    {
        Http::fake(['*/v3/company/*/query*' => Http::response([
            'QueryResponse' => ['Account' => [
                ['Id' => '88', 'Name' => 'Consulting Income', 'Classification' => 'Revenue', 'AcctNum' => '4200'],
            ]],
        ], 200)]);

        $count = $this->service()->pullAccounts($this->connection());

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('accounts', ['qbo_id' => '88', 'account_name' => 'Consulting Income', 'account_type' => 'revenue']);
    }

    public function test_push_bill_stores_remote_id(): void
    {
        Http::fake(['*/v3/company/*/bill*' => Http::response(['Bill' => ['Id' => '70', 'SyncToken' => '0']], 200)]);

        $vendor = Vendor::factory()->create();
        $bill = Bill::factory()->create(['vendor_id' => $vendor->vendor_id, 'total_amount' => 480]);

        $this->service()->pushBill($bill, $this->connection());

        $this->assertSame('70', $bill->fresh()->qbo_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v3/company/4620816365/bill') && $r->method() === 'POST');
    }

    public function test_pull_bills_creates_local_bills(): void
    {
        Http::fake(['*/v3/company/*/query*' => Http::response([
            'QueryResponse' => ['Bill' => [
                ['Id' => '91', 'TotalAmt' => 250.00, 'TxnDate' => '2026-06-01', 'VendorRef' => ['value' => '3', 'name' => 'Acme Supplies']],
            ]],
        ], 200)]);

        $count = $this->service()->pullBills($this->connection());

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('bills', ['qbo_id' => '91', 'total_amount' => 250.00]);
        $this->assertDatabaseHas('vendors', ['name' => 'Acme Supplies']);
    }

    public function test_expired_connection_reuses_owned_vendor_after_a_successful_token_refresh(): void
    {
        Http::preventStrayRequests();
        $connection = $this->connection();
        $connection->update(['token_expires_at' => now()->subMinute()]);
        $vendor = Vendor::factory()->create(['team_id' => $connection->team_id, 'qbo_id' => '200']);
        Http::fake([
            '*/oauth2/v1/tokens/bearer' => Http::response(['access_token' => 'synthetic-new-access', 'expires_in' => 180]),
            '*/v3/company/*/query*' => Http::response(['QueryResponse' => ['Bill' => [
                ['Id' => '301', 'TotalAmt' => '19.70', 'TxnDate' => '2026-06-01', 'VendorRef' => ['value' => '200']],
            ]]]),
        ]);

        $this->assertSame(1, $this->service()->pullBills($connection));
        $this->assertDatabaseHas('bills', ['qbo_id' => '301', 'vendor_id' => $vendor->getKey(), 'team_id' => $connection->team_id]);
        $this->assertSame('synthetic-new-access', $connection->fresh()->access_token);
        $this->assertSame('refresh-test-token', $connection->fresh()->refresh_token);
        $this->assertTrue($connection->fresh()->token_expires_at->isFuture());
        $this->assertNotNull($connection->fresh()->last_synced_at);
        Http::assertSent(fn ($request) => ($request->data()['grant_type'] ?? null) === 'refresh_token' && ($request->data()['refresh_token'] ?? null) === 'refresh-test-token');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/query') && $request->hasHeader('Authorization', 'Bearer synthetic-new-access'));
        Http::assertSentCount(2);
    }

    #[DataProvider('malformedCredentials')]
    public function test_malformed_refresh_never_overwrites_credentials_or_starts_sync(array $payload): void
    {
        Http::preventStrayRequests();
        $connection = $this->connection();
        $connection->update(['token_expires_at' => now()->subMinute()]);
        $stored = $connection->fresh()->getRawOriginal();
        Http::fake(['*/oauth2/v1/tokens/bearer' => Http::response($payload)]);

        try {
            $this->service()->pullBills($connection);
            $this->fail('Malformed credentials were accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('QuickBooks returned invalid OAuth credentials.', $error->getMessage());
        }
        $this->assertSame($stored, $connection->fresh()->getRawOriginal());
        $this->assertDatabaseCount('bills', 0);
        Http::assertSentCount(1);
    }

    public static function malformedCredentials(): array
    {
        return [
            'blank access token' => [['access_token' => '  ', 'expires_in' => 300]],
            'invalid replacement refresh token' => [['access_token' => 'synthetic', 'refresh_token' => [], 'expires_in' => 300]],
            'expired credentials' => [['access_token' => 'synthetic', 'expires_in' => 0]],
            'fractional lifetime' => [['access_token' => 'synthetic', 'expires_in' => '1.5']],
            'non numeric lifetime' => [['access_token' => 'synthetic', 'expires_in' => true]],
        ];
    }

    public function test_callback_does_not_save_an_unrenewable_connection(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/oauth2/v1/tokens/bearer' => Http::response(['access_token' => 'synthetic-access-only'])]);
        try {
            $this->service()->handleCallback($this->user->getKey(), 'synthetic-code', 'test-realm', $this->user->current_team_id);
            $this->fail('An unrenewable connection was accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('QuickBooks did not return a refresh credential.', $error->getMessage());
        }
        $this->assertDatabaseCount('qbo_connections', 0);
        Http::assertSentCount(1);
    }
}

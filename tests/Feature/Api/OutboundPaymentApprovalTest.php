<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\ApprovableApproved;
use App\Exceptions\ApprovalDeniedException;
use App\Listeners\SendApprovedOutboundPayment;
use App\Models\ApprovalRule;
use App\Models\BankConnection;
use App\Models\OutboundPayment;
use App\Models\Team;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OutboundPaymentApprovalTest extends TestCase
{
    use RefreshDatabase;

    private int $team;

    private User $maker;

    private BankConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        config()->set('services.revolut', [
            'client_id' => 'test_client',
            'client_secret' => 'test_secret',
            'environment' => 'sandbox',
            'redirect_uri' => 'https://app.test/api/revolut/callback',
        ]);

        $this->maker = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($this->maker);
        $this->maker = $this->maker->fresh();
        $this->team = (int) $this->maker->current_team_id;
        setPermissionsTeamId($this->team);
        Role::findOrCreate('approver', 'web');
        $this->maker->assignRole('approver');

        $this->connection = BankConnection::create([
            'user_id' => $this->maker->id,
            'team_id' => $this->team,
            'bank_id' => 'revolut',
            'institution_name' => 'Revolut Business',
            'revolut_access_token' => 'access-token',
            'revolut_token_expires_at' => now()->addHour(),
            'status' => 'active',
        ]);
    }

    private function payload(float $amount): array
    {
        return [
            'idempotency_key' => 'key-'.$amount,
            'account_id' => 'acc-1',
            'receiver' => ['counterparty_id' => 'cp-1'],
            'amount' => $amount,
            'currency' => 'GBP',
            'reference' => 'Invoice 42',
        ];
    }

    private function rule(float $threshold): void
    {
        ApprovalRule::create([
            'team_id' => $this->team,
            'approvable_type' => 'OutboundPayment',
            'min_amount' => $threshold,
            'steps' => ['approver'],
            'is_active' => true,
        ]);
    }

    public function test_payment_below_threshold_sends_immediately(): void
    {
        Http::fake(['sandbox-b2b.revolut.com/api/1.0/pay' => Http::response(['id' => 'pay-1'], 200)]);
        $this->rule(1000); // threshold 1000; a 500 payment is below it -> auto-approve

        Sanctum::actingAs($this->maker, ['payments:write']);
        $response = $this->postJson("/api/revolut/connections/{$this->connection->id}/pay", $this->payload(500));

        $response->assertCreated();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/pay'));
        $this->assertSame('sent', OutboundPayment::first()->status);
    }

    public function test_payment_above_threshold_requires_approval(): void
    {
        Http::fake();
        $this->rule(1000);

        Sanctum::actingAs($this->maker, ['payments:write']);
        $response = $this->postJson("/api/revolut/connections/{$this->connection->id}/pay", $this->payload(5000));

        $response->assertStatus(202)->assertJsonPath('status', 'pending_approval');
        Http::assertNothingSent(); // no money moves until approved
        $this->assertDatabaseHas('outbound_payments', [
            'team_id' => $this->team,
            'status' => 'pending_approval',
            'approval_status' => 'pending',
        ]);
    }

    public function test_approval_by_a_second_user_executes_the_payment(): void
    {
        Http::fake(['sandbox-b2b.revolut.com/api/1.0/pay' => Http::response(['id' => 'pay-9'], 200)]);
        $this->rule(1000);

        Sanctum::actingAs($this->maker, ['payments:write']);
        $this->postJson("/api/revolut/connections/{$this->connection->id}/pay", $this->payload(5000))->assertStatus(202);

        // A different approver on the same team approves.
        $checker = User::factory()->create(['current_team_id' => $this->team]);
        Team::findOrFail($this->team)->users()->attach($checker, ['role' => 'accountant']);
        $checker->assignRole('approver');

        $payment = OutboundPayment::first();
        $step = $payment->approvalRequest()->first()->steps()->first();
        app(ApprovalService::class)->approve($step, $checker);

        $payment->refresh();
        $this->assertSame('sent', $payment->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/pay') && $r['request_id'] === $payment->idempotency_key);
    }

    public function test_maker_cannot_approve_their_own_payment(): void
    {
        Http::fake();
        $this->rule(1000);

        Sanctum::actingAs($this->maker, ['payments:write']);
        $this->postJson("/api/revolut/connections/{$this->connection->id}/pay", $this->payload(5000))->assertStatus(202);

        $payment = OutboundPayment::first();
        $step = $payment->approvalRequest()->first()->steps()->first();

        // Maker has the approver role, but maker != checker must block self-approval.
        $this->expectException(ApprovalDeniedException::class);
        app(ApprovalService::class)->approve($step, $this->maker->fresh());
    }

    #[DataProvider('blockedPaymentAuthorityStates')]
    public function test_approved_synthetic_intent_cannot_call_a_provider_without_current_authority(string $state): void
    {
        Http::preventStrayRequests();
        config(['finance-suite.demo' => $state === 'demo']);
        $payment = OutboundPayment::create([
            'team_id' => $this->team, 'bank_connection_id' => $this->connection->getKey(),
            'requested_by' => $this->maker->getKey(), 'account_id' => 'synthetic-bank-account',
            'receiver' => ['counterparty_id' => 'synthetic-payee'], 'amount' => '50.00', 'currency' => 'GBP',
            'reference' => 'Synthetic approval test', 'idempotency_key' => 'synthetic-approval-fixture', 'status' => OutboundPayment::STATUS_PENDING_APPROVAL,
            'approval_status' => 'approved',
        ]);
        $snapshot = $payment->fresh();

        match ($state) {
            'inactive connection' => $this->connection->update(['status' => 'disconnected']),
            'paused workspace' => Team::findOrFail($this->team)->forceFill(['status' => 'inactive'])->save(),
            'outdated approval' => $payment->update(['approval_status' => 'pending']),
            default => null,
        };

        app(SendApprovedOutboundPayment::class)->handle(new ApprovableApproved($snapshot));
        Http::assertNothingSent();
        $this->assertNull($payment->fresh()->sent_at);
        $this->assertSame(
            in_array($state, ['inactive connection', 'paused workspace'], true) ? OutboundPayment::STATUS_FAILED : OutboundPayment::STATUS_PENDING_APPROVAL,
            $payment->fresh()->status,
        );
    }

    public static function blockedPaymentAuthorityStates(): array
    {
        return [['demo'], ['inactive connection'], ['paused workspace'], ['outdated approval']];
    }
}

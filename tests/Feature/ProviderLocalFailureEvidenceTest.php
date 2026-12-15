<?php

declare(strict_types=1);

use App\Http\Controllers\Api\WiseWebhookController;
use App\Models\BankConnection;
use App\Models\User;
use App\Services\PlaidService;
use App\Services\TeamManagementService;
use App\Services\WiseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Log::spy();
});

it('refuses false Plaid success and does not expose synthetic bank evidence when the list is temporarily unavailable', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $link = BankConnection::factory()->active()->create([
        'team_id' => $team->getKey(), 'bank_id' => 'plaid', 'plaid_access_token' => 'synthetic-private-context',
    ]);
    $before = $link->fresh()->getRawOriginal();
    $events = BankConnection::getEventDispatcher();
    BankConnection::setEventDispatcher(clone $events);
    try {
        BankConnection::retrieved(static fn () => throw new RuntimeException('Test-only diagnostic: synthetic-private-context'));
        $this->actingAs($owner->fresh())->getJson('/api/plaid/connections')
            ->assertStatus(500)->assertExactJson(['success' => false, 'message' => 'Failed to retrieve connections']);
    } finally {
        BankConnection::setEventDispatcher($events);
    }
    Log::shouldHaveReceived('error')->once()->with('Failed to list bank connections', [
        'user_id' => $owner->getKey(), 'exception_type' => RuntimeException::class,
    ]);
    expect($link->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});

it('does not claim local bank disconnection when the synthetic bank confirmed but the local write failed', function (): void {
    config(['finance-suite.demo' => false]);
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $link = BankConnection::factory()->active()->create([
        'team_id' => $team->getKey(), 'bank_id' => 'plaid', 'plaid_access_token' => 'synthetic-only-grant',
        'plaid_item_id' => 'synthetic-only-item', 'plaid_cursor' => 'synthetic-prior-checkpoint',
    ]);
    $before = $link->fresh()->getRawOriginal();
    $this->mock(PlaidService::class)->shouldReceive('removeItem')->once()->with('synthetic-only-grant')->andReturn(true);
    BankConnection::updating(static fn (BankConnection $row): ?bool => $row->isDirty('status') ? false : null);
    $this->actingAs($owner->fresh())->deleteJson('/api/plaid/connections/'.$link->getKey())
        ->assertStatus(500)->assertExactJson(['success' => false, 'message' => 'Failed to remove connection.']);
    expect($link->fresh()->getRawOriginal())->toBe($before);
    Log::shouldHaveReceived('error')->once()->with('Failed to remove bank connection', [
        'connection_id' => $link->getKey(), 'exception_type' => DomainException::class,
    ]);
    Http::assertNothingSent();
});

it('keeps the existing Wise callback acknowledgement semantics without leaking verification failure details', function (): void {
    config(['services.wise.webhook_public_key' => 'local synthetic verifier fixture']);
    $before = BankConnection::count();
    $this->mock(WiseService::class)->shouldReceive('verifyWebhookSignature')->once()
        ->andThrow(new RuntimeException('Unpublished synthetic verifier diagnostics'));
    $response = app(WiseWebhookController::class)->handle(Request::create('/synthetic-wise-callback', 'POST'));
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['success' => false, 'message' => 'Webhook processing failed'])
        ->and(BankConnection::count())->toBe($before);
    Log::shouldHaveReceived('error')->once()->with('Wise webhook processing failed', ['exception_class' => RuntimeException::class]);
    Http::assertNothingSent();
});

<?php

declare(strict_types=1);

use App\Models\QboConnection;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

it('reports the outcome of a synthetic local QBO disconnect without an external request', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    Sanctum::actingAs($owner->fresh());
    $connection = QboConnection::create([
        'user_id' => $owner->getKey(), 'team_id' => $team->getKey(), 'realm_id' => 'synthetic-only-realm',
        'status' => 'active', 'access_token' => 'not-a-real-provider-token',
        'refresh_token' => 'not-a-real-refresh-token', 'token_expires_at' => now()->addHour(),
    ]);
    $before = $connection->fresh()->getRawOriginal();
    $refuse = true;
    QboConnection::deleting(static function () use (&$refuse): ?bool {
        return $refuse ? false : null;
    });
    $path = '/api/qbo/connections/'.$connection->getKey();
    $this->deleteJson($path)->assertConflict()->assertJsonPath('message', 'QuickBooks connection could not be disconnected.');
    expect($connection->fresh()->getRawOriginal())->toBe($before);

    $refuse = false;
    $this->deleteJson($path)->assertOk()->assertExactJson(['success' => true]);
    $this->assertModelMissing($connection);
    Http::assertNothingSent();
});

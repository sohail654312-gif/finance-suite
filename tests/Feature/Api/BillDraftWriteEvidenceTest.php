<?php

declare(strict_types=1);

use App\Models\Bill;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

it('lists only the selected synthetic payable drafts and reports saved carrier outcomes accurately', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $otherTeam = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    Sanctum::actingAs($owner->fresh(), ['bills:read', 'bills:write']);
    $vendor = Vendor::factory()->create(['team_id' => $team->getKey()]);
    $draft = Bill::factory()->create([
        'team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(), 'notes' => 'Synthetic original note', 'status' => 'draft',
    ]);
    Bill::factory()->create(['team_id' => $otherTeam->getKey(), 'status' => 'draft']);
    $this->getJson('/api/v1/bills')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.bill_id', $draft->getKey());
    $before = $draft->fresh()->getRawOriginal();

    Bill::creating(static fn (Bill $bill): ?bool => $bill->notes === 'Synthetic refusal on creation' ? false : null);
    $this->postJson('/api/v1/bills', [
        'vendor_id' => $vendor->getKey(), 'bill_date' => '2026-12-01', 'due_date' => '2027-01-01',
        'total_amount' => '27.50', 'notes' => 'Synthetic refusal on creation',
    ])->assertConflict()->assertJsonPath('message', 'Bill draft could not be created.');
    $this->assertDatabaseCount('bills', 2);

    Bill::updating(static fn (Bill $bill): ?bool => $bill->notes === 'Synthetic refusal on update' ? false : null);
    $path = '/api/v1/bills/'.$draft->getKey();
    $this->putJson($path, ['notes' => 'Synthetic refusal on update'])->assertConflict()
        ->assertJsonPath('message', 'Bill changes could not be saved.');
    expect($draft->fresh()->getRawOriginal())->toBe($before);

    $refuseRemoval = true;
    Bill::deleting(static function (Bill $bill) use (&$refuseRemoval, $draft): ?bool {
        return $refuseRemoval && $bill->is($draft) ? false : null;
    });
    $this->deleteJson($path)->assertConflict()->assertJsonPath('message', 'Bill draft could not be deleted.');
    $this->assertModelExists($draft);
    $refuseRemoval = false;
    $this->deleteJson($path)->assertOk()->assertExactJson(['deleted' => true]);
    $this->assertSoftDeleted($draft);
    expect(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

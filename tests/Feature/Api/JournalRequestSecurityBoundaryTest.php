<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->requestTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->requestOwner = $owner->fresh();
    $this->actingAs($this->requestOwner);
    $this->requestDebit = Account::factory()->create(['team_id' => $this->requestTeam->getKey(), 'normal_balance' => 'debit']);
    $this->requestCredit = Account::factory()->create(['team_id' => $this->requestTeam->getKey(), 'normal_balance' => 'credit']);
});

it('rejects an empty array key attack before any journal or foreign account reference is persisted', function (): void {
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $foreign = Account::factory()->create(['team_id' => $other->getKey()]);
    $this->postJson('/api/journal-entries', ['entry_date' => '2026-06-01', 'lines' => [
        '' => ['account_id' => $foreign->getKey(), 'debit_amount' => '1.00', 'credit_amount' => '0.00'],
        'offset' => ['account_id' => $this->requestCredit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '1.00'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['lines']);
    expect(JournalEntry::count())->toBe(0);
});

it('records a valid cash classification and rejects unexpected line attributes', function (): void {
    $payload = ['entry_date' => '2026-06-01', 'cash_flow_activity' => 'operating', 'lines' => [
        ['account_id' => $this->requestDebit->getKey(), 'debit_amount' => '1.00', 'credit_amount' => '0.00'],
        ['account_id' => $this->requestCredit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '1.00'],
    ]];
    $bad = $payload;
    $bad['lines'][0]['journal_entry_id'] = 999999;
    $this->postJson('/api/journal-entries', $bad)->assertUnprocessable();
    expect(JournalEntry::count())->toBe(0);
    $this->postJson('/api/journal-entries', $payload)->assertCreated()->assertJsonPath('cash_flow_activity', 'operating');
    expect(JournalEntry::sole()->is_posted)->toBeFalse()->and(JournalEntry::sole()->lines()->count())->toBe(2);
});

it('rechecks current membership and accounting role for native journal authoring', function (): void {
    $member = User::factory()->create(['current_team_id' => $this->requestTeam->getKey()]);
    $this->requestTeam->users()->attach($member, ['role' => 'viewer']);
    $this->actingAs($member);
    $this->postJson('/api/journal-entries', ['entry_date' => '2026-06-01'])->assertForbidden();
    $this->requestTeam->users()->updateExistingPivot($member, ['role' => 'accountant']);
    $this->postJson('/api/journal-entries', ['entry_date' => '2026-06-01'])->assertCreated();
    $this->requestTeam->users()->detach($member);
    $this->getJson('/api/journal-entries')->assertSuccessful()->assertJsonCount(0, 'data');
    $this->deleteJson('/api/journal-entries/'.JournalEntry::sole()->getKey())->assertForbidden();
    expect(JournalEntry::count())->toBe(1);
    DB::table('users')->where('id', $member->getKey())->update(['current_team_id' => null]);
    $this->postJson('/api/journal-entries', ['entry_date' => '2026-06-01'])->assertForbidden();
});

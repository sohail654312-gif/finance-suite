<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\User;
use App\Notifications\ExpenseApprovalNotification;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Notification;

it('records the synthetic expense decision and notifies only its stored preparer', function (bool $accepted): void {
    Notification::fake();
    $reviewer = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($reviewer);
    $preparer = User::factory()->create();
    $team->users()->attach($preparer, ['role' => 'accountant']);
    $this->actingAs($reviewer->fresh());
    $expense = Expense::create([
        'team_id' => $team->getKey(), 'user_id' => $preparer->getKey(),
        'description' => 'Synthetic supplies', 'date' => '2026-12-15',
        'amount' => '100.80', 'approval_status' => 'pending',
    ])->refresh();
    expect($expense->isPending())->toBeTrue()
        ->and($expense->approvalAmount())->toBe(100.8)
        ->and($expense->getAllocatedAmount())->toBe(100.8);

    if ($accepted) {
        $expense->approve();
    } else {
        $expense->reject('Synthetic decision: missing supporting record.');
    }

    $persisted = $expense->fresh();
    expect($persisted->isPending())->toBeFalse()
        ->and($persisted->approval_status)->toBe($accepted ? 'approved' : 'rejected')
        ->and($persisted->amount)->toBe('100.80')
        ->and($persisted->user_id)->toBe($preparer->getKey())
        ->and($persisted->approved_by)->toBe($accepted ? $reviewer->getKey() : null)
        ->and($persisted->rejection_reason)->toBe($accepted ? null : 'Synthetic decision: missing supporting record.');
    Notification::assertSentTo($preparer, ExpenseApprovalNotification::class);
    Notification::assertNotSentTo($reviewer, ExpenseApprovalNotification::class);
    Notification::assertCount(1);
})->with([true, false]);

it('does not open a native adjusting review for an ordinary posted journal', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $debit = Account::factory()->create(['team_id' => $team->getKey(), 'normal_balance' => 'debit', 'balance' => '0.00']);
    $credit = Account::factory()->create(['team_id' => $team->getKey(), 'normal_balance' => 'credit', 'balance' => '0.00']);
    $journal = JournalEntry::factory()->create(['team_id' => $team->getKey(), 'user_id' => $owner->getKey(), 'entry_type' => 'general']);
    $journal->lines()->create(['account_id' => $debit->getKey(), 'debit_amount' => '7.45', 'credit_amount' => '0.00']);
    $journal->lines()->create(['account_id' => $credit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '7.45']);
    expect($journal->approvalAmount())->toBe(7.45);
    $journal->post();
    $before = $journal->fresh()->getRawOriginal();

    expect(fn () => $journal->submitReversalForApproval())->toThrow(DomainException::class, 'native adjusting journals')
        ->and($journal->fresh()->getRawOriginal())->toBe($before)
        ->and($journal->reversal()->exists())->toBeFalse()
        ->and($debit->fresh()->balance)->toBe('7.45')
        ->and($credit->fresh()->balance)->toBe('7.45');
});

it('reports allocated indirect expenses without rewriting their original decimal amount', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $expense = Expense::create([
        'team_id' => $team->getKey(), 'user_id' => $owner->getKey(),
        'date' => '2026-12-15', 'amount' => '100.80',
        'is_indirect' => true, 'allocation_percentage' => '25.00',
    ])->refresh();
    expect($expense->getAllocatedAmount())->toBe(25.2)
        ->and($expense->fresh()->amount)->toBe('100.80');
});

it('reports the persisted outcome of ordinary journal draft removal without touching account balances', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $draft = JournalEntry::factory()->create(['team_id' => $team->getKey(), 'user_id' => $owner->getKey(), 'entry_type' => 'general']);
    $retained = JournalEntry::factory()->create(['team_id' => $team->getKey(), 'user_id' => $owner->getKey(), 'entry_type' => 'general']);
    JournalEntry::deleting(static fn (JournalEntry $entry): ?bool => $entry->is($retained) ? false : null);

    $this->deleteJson('/api/journal-entries/'.$retained->getKey())->assertConflict();
    $this->assertModelExists($retained);
    $this->deleteJson('/api/journal-entries/'.$draft->getKey())->assertOk()->assertExactJson(['deleted' => true]);
    $this->assertModelMissing($draft);
    $this->assertModelExists($retained);
});

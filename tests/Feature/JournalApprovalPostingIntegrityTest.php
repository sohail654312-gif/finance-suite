<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Actions\PostJournal as PostLedgerJournal;
use Liberu\Accounting\GeneralLedger\Enums\JournalStatus;
use Liberu\Accounting\GeneralLedger\Exceptions\InvalidJournal;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Liberu\Accounting\JournalApprovals\Actions\ConfigureThreshold;
use Liberu\Accounting\JournalApprovals\Actions\DecideJournal;
use Liberu\Accounting\JournalApprovals\Actions\SubmitJournal;
use Liberu\Accounting\JournalApprovals\Enums\ApprovalStatus;
use Liberu\Accounting\JournalApprovals\Exceptions\InvalidApproval;
use Liberu\Accounting\JournalApprovals\Models\ApprovalThreshold;

uses(RefreshDatabase::class);

function protectedLedgerJournal(string $amount = '100.00'): array
{
    $user = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($user);
    $user->refresh();

    $entity = LegalEntity::query()->create([
        'team_id' => $user->current_team_id,
        'name' => 'Approval Entity',
        'currency_code' => 'GBP',
        'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->id,
        'name' => 'Approval Book',
        'code' => 'APPROVAL',
        'accounting_basis' => 'accrual',
    ]);
    $cash = Account::query()->create([
        'legal_entity_id' => $entity->id,
        'code' => '1000',
        'name' => 'Cash',
        'type' => 'asset',
        'normal_balance' => 'debit',
    ]);
    $revenue = Account::query()->create([
        'legal_entity_id' => $entity->id,
        'code' => '4000',
        'name' => 'Revenue',
        'type' => 'revenue',
        'normal_balance' => 'credit',
    ]);

    $journal = app(CreateJournal::class)->handle([
        'book_id' => $book->id,
        'entry_date' => '2026-10-08',
        'description' => 'Protected posting candidate',
    ], [
        ['account_id' => $cash->id, 'debit' => $amount, 'credit' => '0.00'],
        ['account_id' => $revenue->id, 'debit' => '0.00', 'credit' => $amount],
    ]);

    return [$user, $journal];
}

function protectJournal(JournalEntry $journal, int $requiredApprovals = 1): ApprovalThreshold
{
    return ApprovalThreshold::query()->create([
        'team_id' => $journal->team_id,
        'journal_type' => $journal->journal_type->value,
        'minimum_amount' => '50.00',
        'reviewer_role' => 'accountant',
        'required_approvals' => $requiredApprovals,
        'emergency_allowed' => false,
        'active' => true,
    ]);
}

function submitLedgerApproval(JournalEntry $journal, string $amount = '100.00', string $preparer = 'preparer-1')
{
    return app(SubmitJournal::class)->handle([
        'team_id' => $journal->team_id,
        'approval_ref' => 'APR-'.$journal->getKey(),
        'journal_type' => $journal->journal_type->value,
        'journal_source' => 'accounting-general-ledger',
        'journal_ref' => (string) $journal->getKey(),
        'preparer_ref' => $preparer,
        'currency' => 'GBP',
        'amount' => $amount,
    ]);
}

it('blocks a protected ledger journal when no linked approval exists', function (): void {
    [, $journal] = protectedLedgerJournal();
    protectJournal($journal);

    expect(fn () => app(PostLedgerJournal::class)->handle($journal, 'poster-1'))
        ->toThrow(InvalidJournal::class, 'requires an approved posting authorization');

    expect($journal->refresh()->status)->toBe(JournalStatus::Draft);
});

it('rejects self approval and reviewers without the configured role', function (): void {
    [, $journal] = protectedLedgerJournal();
    protectJournal($journal);
    $approval = submitLedgerApproval($journal);

    expect(fn () => app(DecideJournal::class)->handle($approval, 'preparer-1', true, null, ['accountant']))
        ->toThrow(InvalidApproval::class, 'cannot approve their own journal');

    expect(fn () => app(DecideJournal::class)->handle($approval, 'reviewer-1', true, null, ['viewer']))
        ->toThrow(InvalidApproval::class, 'required approval role');

    expect($approval->refresh()->status)->toBe(ApprovalStatus::Pending)
        ->and($approval->decisions()->count())->toBe(0);
});

it('requires the configured number of distinct qualified approvals', function (): void {
    [, $journal] = protectedLedgerJournal();
    protectJournal($journal, 2);
    $approval = submitLedgerApproval($journal);

    $approval = app(DecideJournal::class)->handle($approval, 'reviewer-1', true, null, ['accountant']);
    expect($approval->status)->toBe(ApprovalStatus::Pending);

    expect(fn () => app(PostLedgerJournal::class)->handle($journal, 'poster-1'))
        ->toThrow(InvalidJournal::class, 'requires an approved posting authorization');

    $approval = app(DecideJournal::class)->handle($approval, 'reviewer-2', true, null, ['accountant']);
    expect($approval->status)->toBe(ApprovalStatus::Approved);

    $posted = app(PostLedgerJournal::class)->handle($journal, 'poster-1');

    expect($posted->status)->toBe(JournalStatus::Posted)
        ->and($approval->refresh()->status)->toBe(ApprovalStatus::Posted)
        ->and($approval->decisions()->count())->toBe(2);
});

it('rejects an approval whose amount does not match the protected journal', function (): void {
    [, $journal] = protectedLedgerJournal();
    protectJournal($journal);
    $approval = submitLedgerApproval($journal, '99.00');
    $approval = app(DecideJournal::class)->handle($approval, 'reviewer-1', true, null, ['accountant']);

    expect($approval->status)->toBe(ApprovalStatus::Approved);

    expect(fn () => app(PostLedgerJournal::class)->handle($journal, 'poster-1'))
        ->toThrow(InvalidJournal::class, 'does not match the posting candidate');

    expect($journal->refresh()->status)->toBe(JournalStatus::Draft)
        ->and($approval->refresh()->status)->toBe(ApprovalStatus::Approved);
});

it('does not require approval below a configured posting threshold', function (): void {
    [, $journal] = protectedLedgerJournal('25.00');
    protectJournal($journal);

    $posted = app(PostLedgerJournal::class)->handle($journal, 'poster-1');

    expect($posted->status)->toBe(JournalStatus::Posted);
});

it('rejects approval and threshold amounts that would round or bypass decimal policy', function (mixed $amount): void {
    expect(fn () => app(SubmitJournal::class)->handle(['approval_ref' => 'DECIMAL-SYNTHETIC', 'journal_type' => 'general', 'journal_source' => 'ledger', 'journal_ref' => 'J-SYNTHETIC', 'preparer_ref' => 'synthetic-preparer', 'currency' => 'GBP', 'amount' => $amount]))->toThrow(InvalidApproval::class)
        ->and(fn () => app(ConfigureThreshold::class)->handle(['journal_type' => 'general', 'minimum_amount' => $amount, 'reviewer_role' => 'accountant']))->toThrow(InvalidApproval::class);
    expect(ApprovalThreshold::count())->toBe(0);
    $this->assertDatabaseCount('accounting_journal_approvals', 0);
})->with(['fractional cents' => ['1.001'], 'rounded float input' => [0.30000000000000004], 'scientific notation' => ['1e2'], 'negative' => ['-1.00'], 'array' => [[]], 'missing' => [null], 'out of storage range' => ['1000000000000000000.00']]);

it('requires a positive integer approval count at the threshold service boundary', function (mixed $required): void {
    expect(fn () => app(ConfigureThreshold::class)->handle(['journal_type' => 'general', 'minimum_amount' => '0.00', 'reviewer_role' => 'accountant', 'required_approvals' => $required]))->toThrow(InvalidApproval::class);
    expect(ApprovalThreshold::count())->toBe(0);
})->with([0, -1, true, '1e0', '4294967296']);

it('retains exact decimal approval amounts and a valid zero threshold', function (): void {
    $approval = app(SubmitJournal::class)->handle(['approval_ref' => 'EXACT-SYNTHETIC', 'journal_type' => 'general', 'journal_source' => 'ledger', 'journal_ref' => 'J-SYNTHETIC', 'preparer_ref' => 'synthetic-preparer', 'currency' => 'GBP', 'amount' => '1250.45']);
    $threshold = app(ConfigureThreshold::class)->handle(['journal_type' => 'general', 'minimum_amount' => 0, 'reviewer_role' => 'accountant', 'required_approvals' => 2]);
    expect($approval->amount)->toBe('1250.45')->and($threshold->minimum_amount)->toBe('0.00')->and($threshold->required_approvals)->toBe(2);
});

it('rolls approval and threshold creation back when SQLite loses a stored cent', function (): void {
    $amount = '10000000000000001.01';
    expect(fn () => app(SubmitJournal::class)->handle(['approval_ref' => 'STORAGE-SYNTHETIC', 'journal_type' => 'general', 'journal_source' => 'ledger', 'journal_ref' => 'J-SYNTHETIC', 'preparer_ref' => 'synthetic-preparer', 'currency' => 'GBP', 'amount' => $amount]))->toThrow(InvalidApproval::class, 'cannot preserve')
        ->and(fn () => app(ConfigureThreshold::class)->handle(['journal_type' => 'general', 'minimum_amount' => $amount, 'reviewer_role' => 'accountant']))->toThrow(InvalidApproval::class, 'cannot preserve');
    expect(ApprovalThreshold::count())->toBe(0);
    $this->assertDatabaseCount('accounting_journal_approvals', 0);
});

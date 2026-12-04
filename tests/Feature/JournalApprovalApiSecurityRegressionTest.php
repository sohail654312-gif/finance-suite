<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Laravel\Sanctum\Sanctum;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Enums\JournalStatus;
use Liberu\Accounting\JournalApprovals\Actions\SubmitJournal;
use Liberu\Accounting\JournalApprovals\Enums\ApprovalStatus;
use Liberu\Accounting\JournalApprovals\Models\ApprovalThreshold;
use Liberu\Accounting\JournalApprovals\Models\JournalApproval;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['accounting-periods.setup_mode' => true]);
    $this->approvalOwner = User::factory()->create();
    $this->approvalTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->approvalOwner);
    $this->approvalOwner->refresh();
    $this->approvalStranger = User::factory()->create();
    $this->approvalOtherTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->approvalStranger);
    $this->approvalStranger->refresh();
    $this->approvalAttributes = ['approval_ref' => 'SYNTHETIC-APPROVAL', 'journal_type' => 'general', 'journal_source' => 'ledger', 'journal_ref' => 'SYNTHETIC-REFERENCE', 'currency' => 'GBP', 'amount' => '100.00'];
    $this->ownedApproval = app(SubmitJournal::class)->handle($this->approvalAttributes + ['team_id' => $this->approvalTeam->id, 'preparer_ref' => (string) $this->approvalOwner->id]);
    $this->foreignApproval = app(SubmitJournal::class)->handle(array_replace($this->approvalAttributes, ['approval_ref' => 'FOREIGN-SYNTHETIC', 'team_id' => $this->approvalOtherTeam->id, 'preparer_ref' => (string) $this->approvalStranger->id]));
});

it('lists only the selected company and rejects an injected company filter', function (): void {
    Sanctum::actingAs($this->approvalOwner->fresh(), ['accounting.journal-approvals.read']);
    $this->getJson('/api/v1/accounting/journal-approvals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->ownedApproval->id);
    $this->getJson('/api/v1/accounting/journal-approvals?team_id='.$this->approvalOtherTeam->id)->assertForbidden();
    $this->getJson('/api/v1/accounting/journal-approvals?status=invalid')->assertUnprocessable();
    $this->getJson('/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id)->assertOk();
    $this->getJson('/api/v1/accounting/journal-approvals/'.$this->foreignApproval->id)->assertForbidden();
});

it('blocks every foreign approval mutation before changing state or evidence', function (string $operation): void {
    Sanctum::actingAs($this->approvalOwner->fresh(), ['accounting.journal-approvals.write']);
    $payload = match ($operation) {
        'decide' => ['approved' => true, 'actor_ref' => (string) $this->approvalOwner->id],
        'post' => ['emergency' => true, 'reason' => 'Synthetic forged reason'],
        'evidence' => ['kind' => 'invoice', 'file_ref' => 'synthetic/file'],
    };
    $this->postJson('/api/v1/accounting/journal-approvals/'.$this->foreignApproval->id.'/'.$operation, $payload)->assertForbidden();
    expect($this->foreignApproval->fresh()->status)->toBe(ApprovalStatus::Pending)
        ->and($this->foreignApproval->decisions()->count())->toBe(0)->and($this->foreignApproval->evidence()->count())->toBe(0);
})->with(['decide', 'post', 'evidence']);

it('requires a token capability and a selected persisted company', function (bool $owned): void {
    Sanctum::actingAs($owned ? $this->approvalOwner->fresh() : User::factory()->create(), $owned ? [] : ['accounting.journal-approvals.read', 'accounting.journal-approvals.write']);
    $this->getJson('/api/v1/accounting/journal-approvals')->assertForbidden();
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($this->approvalAttributes, ['approval_ref' => 'DENIED']))->assertForbidden();
    expect(JournalApproval::count())->toBe(2);
})->with([true, false]);

it('binds new approval preparation to the authenticated owner and rejects lifecycle injection', function (): void {
    Sanctum::actingAs($this->approvalOwner->fresh(), ['accounting.journal-approvals.write']);
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($this->approvalAttributes, ['approval_ref' => 'NEW-SYNTHETIC']))
        ->assertOk()->assertJsonPath('data.preparer_ref', (string) $this->approvalOwner->id)->assertJsonPath('data.status', 'pending');
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($this->approvalAttributes, ['approval_ref' => 'SPOOFED-PREPARER', 'preparer_ref' => (string) $this->approvalStranger->id]))->assertForbidden();
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($this->approvalAttributes, ['approval_ref' => 'SPOOFED-TEAM', 'team_id' => $this->approvalOtherTeam->id]))->assertForbidden();
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($this->approvalAttributes, ['approval_ref' => 'SPOOFED-STATUS', 'status' => 'approved', 'reviewer_ref' => 'spoofed-reviewer', 'posted_at' => now()->toIso8601String()]))->assertUnprocessable();
    expect(JournalApproval::count())->toBe(3);
});

it('does not let an ordinary member mutate owner-controlled approval settings', function (string $operation): void {
    $member = User::factory()->create(['current_team_id' => $this->approvalTeam->id]);
    $this->approvalTeam->users()->attach($member->id, ['role' => 'editor']);
    Sanctum::actingAs($member, ['accounting.journal-approvals.write']);
    $url = match ($operation) {
        'store' => '/api/v1/accounting/journal-approvals',
        'threshold' => '/api/v1/accounting/journal-approvals/thresholds',
        default => '/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id.'/'.$operation,
    };
    $payload = match ($operation) {
        'store' => $this->approvalAttributes,
        'threshold' => ['journal_type' => 'general', 'minimum_amount' => '0.00', 'reviewer_role' => 'accountant'],
        'evidence' => ['kind' => 'invoice'],
        'post' => ['emergency' => true, 'reason' => 'Synthetic reason'],
    };
    $this->postJson($url, $payload)->assertForbidden();
    expect($this->ownedApproval->fresh()->status)->toBe(ApprovalStatus::Pending)->and(ApprovalThreshold::count())->toBe(0);
})->with(['store', 'threshold', 'evidence', 'post']);

it('rejects spoofed reviewers and caller-supplied role claims', function (): void {
    ApprovalThreshold::create(['team_id' => $this->approvalTeam->id, 'journal_type' => 'general', 'minimum_amount' => '50.00', 'reviewer_role' => 'accountant', 'required_approvals' => 1, 'active' => true]);
    $member = User::factory()->create(['current_team_id' => $this->approvalTeam->id]);
    $this->approvalTeam->users()->attach($member->id, ['role' => 'editor']);
    Sanctum::actingAs($member, ['accounting.journal-approvals.write']);
    $this->postJson('/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id.'/decide', ['approved' => true, 'actor_ref' => (string) $this->approvalStranger->id])->assertForbidden();
    $this->postJson('/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id.'/decide', ['approved' => true, 'actor_roles' => ['accountant'], 'metadata' => ['reviewer_role' => 'accountant']])->assertUnprocessable();
    expect($this->ownedApproval->fresh()->status)->toBe(ApprovalStatus::Pending)->and($this->ownedApproval->decisions()->count())->toBe(0);
});

it('uses the actual company reviewer role and restores the prior permission context', function (): void {
    ApprovalThreshold::create(['team_id' => $this->approvalTeam->id, 'journal_type' => 'general', 'minimum_amount' => '50.00', 'reviewer_role' => 'accountant', 'required_approvals' => 1, 'active' => true]);
    $member = User::factory()->create(['current_team_id' => $this->approvalTeam->id]);
    $this->approvalTeam->users()->attach($member->id, ['role' => 'editor']);
    $role = Role::create(['team_id' => $this->approvalTeam->id, 'name' => 'accountant', 'guard_name' => 'web']);
    setPermissionsTeamId($this->approvalTeam->id);
    $member->assignRole($role);
    setPermissionsTeamId($this->approvalOtherTeam->id);
    Sanctum::actingAs($member->fresh(), ['accounting.journal-approvals.write']);
    $this->postJson('/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id.'/decide', ['approved' => true])
        ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reviewer_ref', (string) $member->id);
    expect(getPermissionsTeamId())->toBe($this->approvalOtherTeam->id)
        ->and($this->ownedApproval->decisions()->sole()->actor_ref)->toBe((string) $member->id)
        ->and($this->ownedApproval->decisions()->sole()->metadata['reviewer_role'])->toBe('accountant');
});

it('requires an explicit emergency policy before changing generic approval metadata', function (): void {
    Sanctum::actingAs($this->approvalOwner->fresh(), ['accounting.journal-approvals.write']);
    $url = '/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id.'/post';
    $this->postJson($url, ['emergency' => true, 'reason' => 'Synthetic emergency'])->assertForbidden();
    $threshold = ApprovalThreshold::create(['team_id' => $this->approvalTeam->id, 'journal_type' => 'general', 'minimum_amount' => '50.00', 'reviewer_role' => 'accountant', 'required_approvals' => 1, 'emergency_allowed' => false, 'active' => true]);
    $this->postJson($url, ['emergency' => true, 'reason' => 'Synthetic emergency'])->assertForbidden();
    $threshold->update(['emergency_allowed' => true]);
    $this->postJson($url, ['emergency' => true])->assertUnprocessable();
    $this->postJson($url, ['emergency' => true, 'reason' => 'Synthetic authorized exception'])->assertOk()->assertJsonPath('data.status', 'emergency_posted');
});

it('keeps a linked ledger journal behind the actual posting boundary and rejects foreign references', function (): void {
    $entity = LegalEntity::create(['team_id' => $this->approvalTeam->id, 'name' => 'Synthetic linked entity', 'currency_code' => 'GBP']);
    $book = Book::create(['legal_entity_id' => $entity->id, 'name' => 'Synthetic linked book', 'code' => 'LINKED']);
    $cash = Account::create(['legal_entity_id' => $entity->id, 'code' => '1000', 'name' => 'Cash', 'type' => 'asset', 'normal_balance' => 'debit']);
    $revenue = Account::create(['legal_entity_id' => $entity->id, 'code' => '4000', 'name' => 'Revenue', 'type' => 'revenue', 'normal_balance' => 'credit']);
    $journal = app(CreateJournal::class)->handle(['book_id' => $book->id, 'entry_date' => '2026-10-14'], [['account_id' => $cash->id, 'debit' => '100.00'], ['account_id' => $revenue->id, 'credit' => '100.00']]);
    $data = array_replace($this->approvalAttributes, ['approval_ref' => 'LINKED-SYNTHETIC', 'journal_source' => 'accounting-general-ledger', 'journal_ref' => (string) $journal->id]);
    Sanctum::actingAs($this->approvalOwner->fresh(), ['accounting.journal-approvals.write']);
    $response = $this->postJson('/api/v1/accounting/journal-approvals', $data)->assertOk();
    $approvalId = $response->json('data.id');
    $this->postJson('/api/v1/accounting/journal-approvals/'.$approvalId.'/post', ['emergency' => true, 'reason' => 'Synthetic bypass attempt'])->assertConflict();
    expect($journal->fresh()->status)->toBe(JournalStatus::Draft)->and(JournalApproval::findOrFail($approvalId)->status)->toBe(ApprovalStatus::Pending);
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($data, ['approval_ref' => 'MISMATCH', 'amount' => '99.00']))->assertUnprocessable();
    Sanctum::actingAs($this->approvalStranger->fresh(), ['accounting.journal-approvals.write']);
    $this->postJson('/api/v1/accounting/journal-approvals', array_replace($data, ['approval_ref' => 'FOREIGN-LINK']))->assertNotFound();
});

it('allows owned evidence and threshold configuration while rejecting a foreign threshold target', function (): void {
    Sanctum::actingAs($this->approvalOwner->fresh(), ['accounting.journal-approvals.write']);
    $this->postJson('/api/v1/accounting/journal-approvals/'.$this->ownedApproval->id.'/evidence', ['kind' => 'invoice', 'file_ref' => 'synthetic/file'])->assertOk();
    $payload = ['journal_type' => 'general', 'minimum_amount' => '50.00', 'reviewer_role' => 'accountant', 'required_approvals' => 2];
    $this->postJson('/api/v1/accounting/journal-approvals/thresholds', $payload)->assertCreated();
    $this->postJson('/api/v1/accounting/journal-approvals/thresholds', $payload + ['team_id' => $this->approvalOtherTeam->id])->assertForbidden();
    expect(ApprovalThreshold::sole()->team_id)->toBe($this->approvalTeam->id)->and($this->ownedApproval->evidence()->count())->toBe(1);
});

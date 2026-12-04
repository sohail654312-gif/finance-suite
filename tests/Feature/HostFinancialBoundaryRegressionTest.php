<?php

declare(strict_types=1);

use App\Jobs\SyncAccountingProviderConnectionJob;
use App\Models\Account;
use App\Models\BankStatement;
use App\Models\QboConnection;
use App\Models\ReconciliationRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\QuickBooksService;
use App\Services\ReconciliationService;
use App\Services\TeamManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->boundaryOwner = User::factory()->create();
    $this->boundaryTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->boundaryOwner);
    $this->boundaryOwner->refresh();
    $this->boundaryStranger = User::factory()->create();
    $this->boundaryOtherTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->boundaryStranger);
    $this->boundaryStranger->refresh();
    $this->boundaryAccount = Account::factory()->create(['team_id' => $this->boundaryTeam->id]);
    $this->boundaryOtherAccount = Account::factory()->create(['team_id' => $this->boundaryOtherTeam->id]);
    $this->boundaryStatement = BankStatement::factory()->create(['account_id' => $this->boundaryAccount->id, 'team_id' => $this->boundaryTeam->id, 'statement_date' => '2026-10-14', 'total_credits' => 100, 'total_debits' => 0, 'ending_balance' => 100]);
    $this->boundaryConnection = QboConnection::create(['user_id' => $this->boundaryOwner->id, 'team_id' => $this->boundaryTeam->id, 'realm_id' => 'synthetic-realm', 'access_token' => 'synthetic-token', 'refresh_token' => 'synthetic-refresh', 'token_expires_at' => now()->addHour(), 'status' => 'active']);
});

it('reconciles only the company transactions even when a forged row shares its bank account and statement', function (): void {
    $owned = Transaction::factory()->create(['team_id' => $this->boundaryTeam->id, 'account_id' => $this->boundaryAccount->id, 'bank_statement_id' => $this->boundaryStatement->id, 'transaction_date' => '2026-10-14', 'amount' => 100]);
    $foreign = Transaction::factory()->create(['team_id' => $this->boundaryOtherTeam->id, 'account_id' => $this->boundaryAccount->id, 'bank_statement_id' => $this->boundaryStatement->id, 'transaction_date' => '2026-10-14', 'amount' => 999]);
    $this->actingAs($this->boundaryOwner->fresh());
    $result = app(ReconciliationService::class)->reconcileStatement($this->boundaryStatement);
    expect($result['matched_transactions'])->toBe(1)->and($result['total_credits'])->toEqual(100)
        ->and($result['total_debits'])->toEqual(0)->and($result['balance_discrepancy'])->toEqual(0)
        ->and($result['reconciled'])->toBeTrue()->and($owned->fresh()->reconciled)->toBeTrue()
        ->and($foreign->fresh()->reconciled)->toBeFalse();
});

it('does not use a foreign statement row as an exact or fuzzy match', function (): void {
    $owned = Transaction::factory()->create(['team_id' => $this->boundaryTeam->id, 'account_id' => $this->boundaryAccount->id, 'bank_statement_id' => null, 'transaction_date' => '2026-10-14', 'amount' => 100]);
    $foreign = Transaction::factory()->create(['team_id' => $this->boundaryOtherTeam->id, 'account_id' => $this->boundaryOtherAccount->id, 'bank_statement_id' => $this->boundaryStatement->id, 'transaction_date' => '2026-10-14', 'amount' => 100]);
    $this->actingAs($this->boundaryOwner->fresh());
    $result = app(ReconciliationService::class)->reconcileStatement($this->boundaryStatement);
    expect($result['matched_transactions'])->toBe(0)->and($result['unmatched_transactions'])->toBe(1)
        ->and($result['reconciled'])->toBeFalse()->and($owned->fresh()->reconciled)->toBeFalse()->and($foreign->fresh()->reconciled)->toBeFalse();
});

it('uses the persisted statement owner instead of caller-modified attributes', function (): void {
    $this->actingAs($this->boundaryStranger->fresh());
    $this->boundaryStatement->team_id = $this->boundaryOtherTeam->id;
    $this->boundaryStatement->account_id = $this->boundaryOtherAccount->id;
    expect(fn () => app(ReconciliationService::class)->reconcileStatement($this->boundaryStatement))->toThrow(AuthorizationException::class);
    expect($this->boundaryStatement->fresh()->team_id)->toBe($this->boundaryTeam->id)
        ->and($this->boundaryStatement->fresh()->reconciled)->toBeFalse();
});

it('rejects a statement whose persisted bank account belongs to another company', function (): void {
    $this->boundaryStatement->update(['account_id' => $this->boundaryOtherAccount->id]);
    expect(fn () => app(ReconciliationService::class)->reconcile($this->boundaryStatement))->toThrow(LogicException::class, 'same company');
});

it('rolls earlier reconciled rows back when a later rule targets another company account', function (): void {
    $this->boundaryStatement->update(['total_credits' => 200, 'ending_balance' => 200]);
    $first = Transaction::factory()->create(['team_id' => $this->boundaryTeam->id, 'account_id' => $this->boundaryAccount->id, 'bank_statement_id' => $this->boundaryStatement->id, 'transaction_date' => '2026-10-14', 'amount' => 100, 'description' => 'First valid synthetic row']);
    $later = Transaction::factory()->create(['team_id' => $this->boundaryTeam->id, 'account_id' => $this->boundaryAccount->id, 'bank_statement_id' => $this->boundaryStatement->id, 'transaction_date' => '2026-10-14', 'amount' => 100, 'description' => 'Foreign account target']);
    ReconciliationRule::create(['team_id' => $this->boundaryTeam->id, 'name' => 'Invalid foreign target', 'match_field' => 'description', 'match_operator' => 'contains', 'match_value' => 'Foreign', 'action_account_id' => $this->boundaryOtherAccount->id, 'priority' => 0, 'is_active' => true]);
    $written = [];
    Transaction::updated(function (Transaction $row) use (&$written): void {
        if ($row->reconciled) {
            $written[] = $row->getKey();
        }
    });
    $this->actingAs($this->boundaryOwner->fresh());
    expect(fn () => app(ReconciliationService::class)->reconcileStatement($this->boundaryStatement))->toThrow(LogicException::class, 'rule account');
    expect($written)->toContain($first->getKey())->and($first->fresh()->reconciled)->toBeFalse()
        ->and($later->fresh()->reconciled)->toBeFalse()->and($later->fresh()->debit_account_id)->toBeNull()
        ->and($this->boundaryStatement->fresh()->reconciled)->toBeFalse();
});

it('rolls matched rows back when saving the statement result fails', function (): void {
    $row = Transaction::factory()->create(['team_id' => $this->boundaryTeam->id, 'account_id' => $this->boundaryAccount->id, 'bank_statement_id' => $this->boundaryStatement->id, 'transaction_date' => '2026-10-14', 'amount' => 100]);
    BankStatement::updating(fn () => throw new RuntimeException('Synthetic statement persistence failure'));
    $this->actingAs($this->boundaryOwner->fresh());
    try {
        expect(fn () => app(ReconciliationService::class)->reconcileStatement($this->boundaryStatement))->toThrow(RuntimeException::class, 'Synthetic statement persistence failure');
        expect($row->fresh()->reconciled)->toBeFalse()->and($this->boundaryStatement->fresh()->reconciled)->toBeFalse();
    } finally {
        BankStatement::flushEventListeners();
    }
});

it('preserves the requesting company across queue serialization and a later selected-team change', function (): void {
    $this->actingAs($this->boundaryOwner->fresh());
    $job = unserialize(serialize(new SyncAccountingProviderConnectionJob('qbo', $this->boundaryConnection->id)));
    expect($job->requestingUserId)->toBe($this->boundaryOwner->id)->and($job->requestingTeamId)->toBe($this->boundaryTeam->id);
    Auth::logout();
    $this->boundaryOwner->forceFill(['current_team_id' => $this->boundaryOtherTeam->id])->save();
    $this->mock(QuickBooksService::class)->shouldReceive('sync')->once()->withArgs(fn ($connection): bool => $connection->is($this->boundaryConnection))->andReturn([]);
    $job->handle();
    Http::assertNothingSent();
});

it('rejects a queued foreign connection even after authentication is removed for the worker', function (): void {
    $foreign = QboConnection::create(['user_id' => $this->boundaryStranger->id, 'team_id' => $this->boundaryOtherTeam->id, 'realm_id' => 'synthetic-other-realm', 'access_token' => 'synthetic-token', 'status' => 'active']);
    $this->actingAs($this->boundaryOwner->fresh());
    $job = new SyncAccountingProviderConnectionJob('qbo', $foreign->id);
    Auth::logout();
    $this->mock(QuickBooksService::class)->shouldNotReceive('sync');
    expect(fn () => $job->handle())->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('rechecks revoked or deleted queue actors before provider calls', function (bool $deleted): void {
    $member = User::factory()->create(['current_team_id' => $this->boundaryTeam->id]);
    $this->boundaryTeam->users()->attach($member->id, ['role' => 'editor']);
    $this->actingAs($member);
    $job = new SyncAccountingProviderConnectionJob('qbo', $this->boundaryConnection->id);
    Auth::logout();
    if ($deleted) {
        $member->delete();
    } else {
        $this->boundaryTeam->users()->detach($member->id);
    }
    $this->mock(QuickBooksService::class)->shouldNotReceive('sync');
    expect(fn () => $job->handle())->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
})->with([false, true]);

it('rejects an authenticated queue request without selected company membership', function (): void {
    $this->actingAs(User::factory()->create());
    expect(fn () => new SyncAccountingProviderConnectionJob('qbo', $this->boundaryConnection->id))->toThrow(AuthorizationException::class);
});

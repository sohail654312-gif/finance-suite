<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Auth\Access\AuthorizationException;
use Liberu\Accounting\Core\Support\TenantOwnership;
use Liberu\Accounting\GeneralLedger\Events\AuthorizingJournalPost;
use Liberu\Accounting\GeneralLedger\Exceptions\InvalidJournal;
use Liberu\Accounting\JournalApprovals\Enums\ApprovalStatus;
use Liberu\Accounting\JournalApprovals\Enums\DecisionType;
use Liberu\Accounting\JournalApprovals\Models\ApprovalThreshold;
use Liberu\Accounting\JournalApprovals\Models\JournalApproval;

final class RequireJournalApprovalForPosting
{
    public function handle(AuthorizingJournalPost $event): void
    {
        $journal = $event->journal;
        $teamId = $journal->getAttribute('team_id');

        $user = auth()->user();
        if ($user !== null && (! TenantOwnership::owns($user, $teamId)
            || ($event->actor !== null && (string) $event->actor !== (string) $user->getAuthIdentifier()))) {
            throw new AuthorizationException('Journal posting must be authorized by the selected company actor.');
        }
        if ($user !== null) {
            $persistedActor = $user->fresh();
            $team = $persistedActor?->getRelationValue('currentTeam');
            if ($team === null || (string) $team->getKey() !== (string) $teamId || ! method_exists($persistedActor, 'hasTeamPermission')
                || ! $persistedActor->hasTeamPermission($team, 'accounting.general-ledger.write')) {
                throw new AuthorizationException('The company actor does not have journal posting permission.');
            }
        }

        // Historical unowned modular rows are not guessed into a tenant. They remain
        // outside the protected multi-tenant API path until an explicit ownership
        // migration is performed.
        if (! is_numeric($teamId) || (int) $teamId < 1) {
            return;
        }

        $amount = $journal->totalDebits();
        $threshold = ApprovalThreshold::query()
            ->where('team_id', (int) $teamId)
            ->where('journal_type', $journal->journal_type->value)
            ->where('active', true)
            ->lockForUpdate()
            ->orderByDesc('minimum_amount')
            ->get()
            ->first(fn (ApprovalThreshold $candidate): bool => bccomp($amount, (string) $candidate->getAttribute('minimum_amount'), 2) >= 0);

        if (! $threshold instanceof ApprovalThreshold) {
            return;
        }

        $approval = JournalApproval::query()
            ->where('team_id', (int) $teamId)
            ->where('journal_source', 'accounting-general-ledger')
            ->where('journal_ref', (string) $journal->getKey())
            ->lockForUpdate()
            ->latest('id')
            ->first();

        if (! $approval instanceof JournalApproval || $approval->status !== ApprovalStatus::Approved) {
            throw new InvalidJournal('This journal requires an approved posting authorization.');
        }

        if ($approval->journal_type !== $journal->journal_type->value
            || bccomp((string) $approval->amount, $amount, 2) !== 0) {
            throw new InvalidJournal('The journal approval does not match the posting candidate.');
        }

        $qualifiedApprovals = $approval->decisions()
            ->where('decision', DecisionType::Approved->value)
            ->get()
            ->filter(fn ($decision): bool => $decision->getAttribute('actor_ref') !== $approval->preparer_ref)
            ->filter(fn ($decision): bool => data_get($decision->getAttribute('metadata'), 'reviewer_role') === $threshold->getAttribute('reviewer_role'))
            ->unique('actor_ref')
            ->count();

        if ($qualifiedApprovals < $threshold->getAttribute('required_approvals')) {
            throw new InvalidJournal('The journal does not have enough qualified approvals.');
        }

        $approval->update([
            'status' => ApprovalStatus::Posted,
            'posted_at' => now(),
        ]);
    }
}

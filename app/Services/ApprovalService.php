<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ApprovableRecord;
use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Notifications\ApprovalRequestedNotification;
use App\Support\PersistedTeamAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ApprovalService
{
    public function __construct(private readonly ApprovalCandidateSnapshot $snapshots) {}

    public function submit(Model $candidate): void
    {
        if (! $candidate->exists || $candidate->isDirty()) {
            throw new ApprovalDeniedException('Save the document before submitting it for approval.');
        }
        DB::transaction(function () use ($candidate): void {
            $source = app(ApprovalSourceLock::class)->acquire($candidate);
            $identity = auth()->user();
            $actor = $identity instanceof User ? User::query()->whereKey($identity->getKey())->lockForUpdate()->first() : null;
            $teamId = (int) $source->getAttribute('team_id');
            if (! $actor instanceof User || ! $this->belongsToTeam($actor, $teamId, selected: true)) {
                throw new ApprovalDeniedException('A persisted member of the document team must submit the approval.');
            }
            if (! $source instanceof ApprovableRecord) {
                throw new ApprovalDeniedException('This document does not support approval.');
            }
            if ($source instanceof JournalEntry && $source->generated_source !== null && ! $this->isCurrentGeneratedDraft($source)) {
                throw new ApprovalDeniedException('Submit a new review from the source document.');
            }
            if ($this->requiresAccountingRole($source) && ! $this->paymentWriter($actor, $teamId)) {
                throw new ApprovalDeniedException('Review submission requires a current accounting team role.');
            }
            $pending = $this->requests($source)->where('status', ApprovalRequest::STATUS_PENDING)->lockForUpdate()->get();
            $rule = $this->currentRule($source, lock: true);
            $this->requireSupplierPaymentPolicy($source, $rule);
            $snapshot = $rule === null ? null : $this->snapshots->capture($source, $rule);
            foreach ($pending as $request) {
                if ($snapshot !== null && $this->matches($request, $snapshot)) {
                    return;
                }
                if (! $request->forceFill(['status' => ApprovalRequest::STATUS_REJECTED])->save()) {
                    throw new ApprovalDeniedException('The prior review could not be closed.');
                }
                $request->steps()->whereIn('status', [ApprovalStep::STATUS_PENDING, ApprovalStep::STATUS_ESCALATED])
                    ->update(['status' => ApprovalStep::STATUS_REJECTED, 'reason' => 'Superseded by a new submission.']);
            }
            if ($rule === null) {
                $source->markApproved();

                return;
            }
            $request = new ApprovalRequest();
            $request->forceFill([
                'team_id' => $teamId, 'approvable_type' => $source->getMorphClass(), 'approvable_id' => $source->getKey(),
                'rule_id' => $rule->getKey(), 'status' => ApprovalRequest::STATUS_PENDING, 'current_step' => 1,
                'requested_by' => $actor->getKey(), 'approved_amount' => $snapshot['amount'], 'currency' => $snapshot['currency'],
                'candidate_snapshot' => $snapshot, 'candidate_fingerprint' => $this->snapshots->fingerprint($snapshot),
            ]);
            if (! $request->save()) {
                throw new ApprovalDeniedException('The review request could not be recorded.');
            }
            foreach ($this->snapshots->roles($rule) as $i => $role) {
                $step = $request->steps()->create([
                    'position' => $i + 1, 'role' => $role, 'status' => ApprovalStep::STATUS_PENDING,
                    'deadline_at' => $i === 0 && $rule->deadline_days ? now()->addDays($rule->deadline_days) : null,
                ]);
                if (! $step->exists) {
                    throw new ApprovalDeniedException('The review step could not be recorded.');
                }
            }
            if (! $source->forceFill(['approval_status' => 'pending', 'approved_by' => null, 'approved_at' => null, 'rejection_reason' => null])->save()) {
                throw new ApprovalDeniedException('The document review status could not be recorded.');
            }
            ApprovalRequestedNotification::dispatchToRole($request->steps()->firstOrFail(), $teamId);
        });
        $candidate->refresh();
    }

    public function canAct(ApprovalStep $step, User $user): bool
    {
        $fresh = ApprovalStep::query()->find($step->getRawOriginal($step->getKeyName(), $step->getKey()));
        $request = $fresh?->request;
        $actor = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
        if (! $fresh instanceof ApprovalStep || ! $request instanceof ApprovalRequest || ! $actor instanceof User
            || $request->status !== ApprovalRequest::STATUS_PENDING || $fresh->position !== $request->current_step
            || ! in_array($fresh->status, [ApprovalStep::STATUS_PENDING, ApprovalStep::STATUS_ESCALATED], true)
            || ! $this->belongsToTeam($actor, (int) $request->team_id, selected: true)) {
            return false;
        }
        $source = $request->approvable;
        if (! $source instanceof Model) {
            return false;
        }
        if ($source instanceof JournalEntry && $source->generated_source !== null && ! $this->isCurrentGeneratedDraft($source)) {
            return false;
        }
        if ($this->requiresAccountingRole($source) && ! $this->paymentWriter($actor, (int) $request->team_id)) {
            return false;
        }
        try {
            $rule = $this->currentRule($source, lock: true);
            if ($rule === null || ! $this->matches($request, $this->snapshots->capture($source, $rule))
                || ($this->snapshots->roles($rule)[$fresh->position - 1] ?? null) !== $fresh->role) {
                return false;
            }
        } catch (ApprovalDeniedException) {
            return false;
        }

        return $this->independent($request, $source, $actor)
            && ($this->hasRole($actor, (int) $request->team_id, (string) $fresh->role)
                || ($fresh->status === ApprovalStep::STATUS_ESCALATED && $rule->fallback_role
                    && $this->hasRole($actor, (int) $request->team_id, (string) $rule->fallback_role)));
    }

    public function approve(ApprovalStep $step, User $user, ?string $reason = null): void
    {
        $this->decide($step, $user, $reason, approve: true);
    }

    public function reject(ApprovalStep $step, User $user, string $reason): void
    {
        $this->decide($step, $user, $reason, approve: false);
    }

    /** Approval flags alone never authorize a policy-controlled operation. */
    public function assertApproved(Model $source): void
    {
        if (! $source->exists) {
            throw new ApprovalDeniedException('Approval requires a persisted document.');
        }
        DB::transaction(function () use ($source): void {
            $persisted = app(ApprovalSourceLock::class)->acquire($source);
            $this->assertEvidence($persisted);
        });
    }

    private function assertEvidence(Model $source): void
    {
        $rule = $this->currentRule($source, lock: true);
        $this->requireSupplierPaymentPolicy($source, $rule);
        if ($rule === null) {
            return;
        }
        $request = $this->requests($source)->latest('id')->lockForUpdate()->first();
        if (! $request instanceof ApprovalRequest || $request->status !== ApprovalRequest::STATUS_APPROVED
            || ! $this->matches($request, $this->snapshots->capture($source, $rule))) {
            throw new ApprovalDeniedException('The current document requires approval of its submitted financial facts.');
        }
        $roles = $this->snapshots->roles($rule);
        $steps = $request->steps()->lockForUpdate()->get();
        if ($steps->count() !== count($roles)) {
            throw new ApprovalDeniedException('The approval chain is incomplete.');
        }
        foreach ($steps as $i => $step) {
            $reviewer = User::query()->whereKey($step->decided_by)->lockForUpdate()->first();
            if ($step->position !== $i + 1 || $step->role !== $roles[$i] || $step->status !== ApprovalStep::STATUS_APPROVED
                || $step->decided_at === null || ! $reviewer instanceof User || ! $this->independent($request, $source, $reviewer)
                || ! $this->belongsToTeam($reviewer, (int) $request->team_id)
                || ($this->requiresAccountingRole($source) && ! $this->paymentWriter($reviewer, (int) $request->team_id))
                || (! $this->hasRole($reviewer, (int) $request->team_id, (string) $step->role)
                    && ! ($step->escalated_at !== null && $rule->fallback_role
                        && $this->hasRole($reviewer, (int) $request->team_id, (string) $rule->fallback_role)))) {
                throw new ApprovalDeniedException('The approval chain requires independent authorized reviewers.');
            }
        }
    }

    private function decide(ApprovalStep $step, User $user, ?string $reason, bool $approve): void
    {
        DB::transaction(function () use ($step, $user, $reason, $approve): void {
            $initial = ApprovalStep::query()->findOrFail($step->getRawOriginal($step->getKeyName(), $step->getKey()));
            $candidate = $initial->request?->approvable;
            if (! $candidate instanceof Model) {
                throw new ApprovalDeniedException('The approval source no longer exists.');
            }
            // Morph metadata alone does not prove that the loaded model supports approval.
            /** @var Model $source */
            $source = app(ApprovalSourceLock::class)->acquire($candidate);
            if (! $source instanceof ApprovableRecord) {
                throw new ApprovalDeniedException('This document does not support approval.');
            }
            $request = ApprovalRequest::query()->whereKey($initial->approval_request_id)->lockForUpdate()->firstOrFail();
            $fresh = $request->steps()->whereKey($initial->getKey())->lockForUpdate()->firstOrFail();
            if ((string) $request->approvable_id !== (string) $source->getKey() || $request->approvable_type !== $source->getMorphClass()
                || ! $this->canAct($fresh, $user)) {
                throw new ApprovalDeniedException('User may not act on this approval step or the submitted document has changed.');
            }
            if (! $fresh->forceFill(['status' => $approve ? ApprovalStep::STATUS_APPROVED : ApprovalStep::STATUS_REJECTED,
                'decided_by' => $user->getKey(), 'decided_at' => now(), 'reason' => $reason])->save()) {
                throw new ApprovalDeniedException('The reviewer decision could not be recorded.');
            }
            if (! $approve) {
                if (! $request->forceFill(['status' => ApprovalRequest::STATUS_REJECTED])->save()) {
                    throw new ApprovalDeniedException('The rejected review could not be recorded.');
                }
                $request->steps()->whereKeyNot($fresh->getKey())->whereIn('status', [ApprovalStep::STATUS_PENDING, ApprovalStep::STATUS_ESCALATED])
                    ->update(['status' => ApprovalStep::STATUS_REJECTED]);
                $source->markRejected($reason);

                return;
            }
            $next = $request->steps()->where('position', '>', $fresh->position)->orderBy('position')->lockForUpdate()->first();
            if ($next instanceof ApprovalStep) {
                $rule = $request->rule;
                if (! $next->forceFill(['deadline_at' => $rule->deadline_days ? now()->addDays($rule->deadline_days) : null])->save()
                    || ! $request->forceFill(['current_step' => $next->position])->save()) {
                    throw new ApprovalDeniedException('The next review step could not be recorded.');
                }
                ApprovalRequestedNotification::dispatchToRole($next, (int) $request->team_id);

                return;
            }
            if (! $request->forceFill(['status' => ApprovalRequest::STATUS_APPROVED])->save()) {
                throw new ApprovalDeniedException('The completed review could not be recorded.');
            }
            $this->assertApproved($source);
            $source->markApproved();
        });
    }

    private function requireSupplierPaymentPolicy(Model $source, ?ApprovalRule $rule): void
    {
        if ($source instanceof BillPayment && $rule === null && config('finance-suite.require_supplier_payment_review')) {
            throw new ApprovalDeniedException('An active independent supplier payment review rule is required before submission or posting.');
        }
    }

    private function currentRule(Model $source, bool $lock = false): ?ApprovalRule
    {
        return ApprovalRule::matchFor(class_basename($source), $this->snapshots->amount($source), (int) $source->getAttribute('team_id'), $lock);
    }

    /** @return Builder<ApprovalRequest> */
    private function requests(Model $source): Builder
    {
        return ApprovalRequest::query()->where('approvable_type', $source->getMorphClass())->where('approvable_id', $source->getKey());
    }

    /** @param array<string, mixed> $snapshot */
    private function matches(ApprovalRequest $request, array $snapshot): bool
    {
        return $request->requested_by !== null && is_array($request->candidate_snapshot)
            && is_string($request->candidate_fingerprint)
            && hash_equals($request->candidate_fingerprint, $this->snapshots->fingerprint($request->candidate_snapshot))
            && hash_equals($request->candidate_fingerprint, $this->snapshots->fingerprint($snapshot))
            && (string) $request->approved_amount === $snapshot['amount'] && $request->currency === $snapshot['currency']
            && (int) $request->team_id === $snapshot['team_id'] && (string) $request->rule_id === $snapshot['policy']['id'];
    }

    private function independent(ApprovalRequest $request, Model $source, User $actor): bool
    {
        return (int) $request->requested_by !== (int) $actor->getKey()
            && (int) $source->getRawOriginal('requested_by') !== (int) $actor->getKey()
            && (! $source instanceof JournalEntry || $source->generated_source === null
                || ((int) $source->getRawOriginal('generated_prepared_by') !== (int) $actor->getKey()
                    && (int) $source->getRawOriginal('generated_originator') !== (int) $actor->getKey()));
    }

    private function requiresAccountingRole(Model $source): bool
    {
        return $source instanceof BillPayment || ($source instanceof JournalEntry && $source->generated_source !== null);
    }

    private function isCurrentGeneratedDraft(JournalEntry $source): bool
    {
        $originalId = GeneratedJournalReview::reversalSourceId($source);
        if ($originalId !== null && ! JournalEntry::query()->whereKey($originalId)
            ->where('team_id', $source->team_id)->where('is_posted', true)
            ->where('entry_type', 'adjusting')->whereNull('generated_source')->whereDoesntHave('reversal')->exists()) {
            return false;
        }

        return ! $source->is_posted && ! JournalEntry::query()
            ->where('generated_source', $source->generated_source)->where('team_id', $source->team_id)
            ->where('id', '>', $source->getKey())->exists();
    }

    private function belongsToTeam(User $actor, int $teamId, bool $selected = false): bool
    {
        if ($teamId < 1 || ($selected && (int) $actor->current_team_id !== $teamId)) {
            return false;
        }

        $team = Team::query()->whereKey($teamId)->where('status', 'active')->lockForUpdate()->first();

        return $team !== null && ((int) $team->user_id === (int) $actor->getKey()
            || PersistedTeamAccess::activeMemberships((int) $actor->getKey())->where('team_id', $teamId)->lockForUpdate()->first() !== null);
    }

    private function hasRole(User $actor, int $teamId, string $role): bool
    {
        return DB::table('model_has_roles as assignments')->join('roles', 'roles.id', '=', 'assignments.role_id')
            ->where('assignments.model_type', $actor->getMorphClass())->where('assignments.model_id', $actor->getKey())
            ->where('assignments.team_id', $teamId)->where('roles.name', $role)->where('roles.guard_name', 'web')
            ->where(fn ($query) => $query->whereNull('roles.team_id')->orWhere('roles.team_id', $teamId))->lockForUpdate()->first() !== null;
    }

    private function paymentWriter(User $actor, int $teamId): bool
    {
        return Team::query()->whereKey($teamId)->where('user_id', $actor->getKey())->where('status', 'active')->exists()
            || PersistedTeamAccess::activeMemberships((int) $actor->getKey())->where('team_id', $teamId)
                ->whereIn('role', ['admin', 'accountant'])->lockForUpdate()->first() !== null;
    }
}

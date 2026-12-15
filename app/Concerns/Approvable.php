<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Events\ApprovableApproved;
use App\Events\ApprovableRejected;
use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Services\ApprovalService;
use App\Services\ApprovalSourceLock;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\DB;

trait Approvable
{
    abstract public function approvalAmount(): float;

    /** @return MorphOne<ApprovalRequest, $this> */
    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'approvable')->latestOfMany();
    }

    public function submitForApproval(): void
    {
        app(ApprovalService::class)->submit($this);
    }

    public function markApproved(): void
    {
        if (! $this->exists || $this->isDirty()) {
            throw new ApprovalDeniedException('Save the document before approving it.');
        }
        DB::transaction(function (): void {
            $source = app(ApprovalSourceLock::class)->acquire($this);
            app(ApprovalService::class)->assertApproved($source);
            $request = $source->approvalRequest()->first();
            $reviewer = $request?->status === ApprovalRequest::STATUS_APPROVED
                ? $request->steps()->where('status', ApprovalStep::STATUS_APPROVED)->orderByDesc('position')->value('decided_by')
                : auth()->id();
            if (! $source->forceFill([
                'approval_status' => 'approved', 'approved_by' => $reviewer, 'approved_at' => now(),
            ])->save()) {
                throw new ApprovalDeniedException('The approved document could not be recorded.');
            }
            event(new ApprovableApproved($source));
        });
        $this->refresh();
    }

    public function markRejected(?string $reason): void
    {
        if (! $this->forceFill([
            'approval_status' => 'rejected',
            'rejection_reason' => $reason,
        ])->save()) {
            throw new ApprovalDeniedException('The rejected document could not be recorded.');
        }

        event(new ApprovableRejected($this, $reason));
    }
}

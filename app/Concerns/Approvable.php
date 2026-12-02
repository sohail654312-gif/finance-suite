<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Events\ApprovableApproved;
use App\Events\ApprovableRejected;
use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Services\ApprovalService;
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
            $source = $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName()))->lockForUpdate()->firstOrFail();
            app(ApprovalService::class)->assertApproved($source);
            $request = $source->approvalRequest()->first();
            $reviewer = $request?->status === ApprovalRequest::STATUS_APPROVED
                ? $request->steps()->where('status', ApprovalStep::STATUS_APPROVED)->orderByDesc('position')->value('decided_by')
                : auth()->id();
            $source->forceFill([
                'approval_status' => 'approved', 'approved_by' => $reviewer, 'approved_at' => now(),
            ])->save();
            event(new ApprovableApproved($source));
        });
        $this->refresh();
    }

    public function markRejected(?string $reason): void
    {
        $this->forceFill([
            'approval_status' => 'rejected',
            'rejection_reason' => $reason,
        ])->save();

        event(new ApprovableRejected($this, $reason));
    }
}

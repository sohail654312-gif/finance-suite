<?php

declare(strict_types=1);

namespace Liberu\Accounting\AuditSupport\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\AuditSupport\Enums\AuditRequestStatus;
use Liberu\Accounting\AuditSupport\Models\AuditRequest;

final class SubmitAuditRequest
{
    public function handle(AuditRequest $request): AuditRequest
    {
        return DB::transaction(function () use ($request): AuditRequest {
            $request = AuditRequest::query()->lockForUpdate()->findOrFail($request->getKey());
            if (! in_array($request->status, [AuditRequestStatus::Open, AuditRequestStatus::InProgress], true)) {
                throw new \InvalidArgumentException('Only open requests may be submitted.');
            }

            $request->update(['status' => AuditRequestStatus::Submitted, 'submitted_at' => now()]);

            return $request;
        });
    }
}

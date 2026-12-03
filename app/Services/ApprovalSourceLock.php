<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApprovalDeniedException;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Model;

/** Approval and settlement writers must acquire payable parent locks in the same order. */
final class ApprovalSourceLock
{
    /** @template T of Model
     * @param  T  $candidate
     * @return T
     */
    public function acquire(Model $candidate): Model
    {
        $key = $candidate->getRawOriginal($candidate->getKeyName(), $candidate->getKey());
        $bill = null;
        if ($candidate instanceof BillPayment) {
            $billId = $candidate->newQuery()->whereKey($key)->value('bill_id');
            $bill = (new Bill())->setConnection($candidate->getConnectionName())->newQuery()->withTrashed()
                ->whereKey($billId)->lockForUpdate()->firstOrFail();
        }
        $source = $candidate->newQuery()->whereKey($key)->lockForUpdate()->firstOrFail();
        if ($bill !== null && (string) $source->getAttribute('bill_id') !== (string) $bill->getKey()) {
            throw new ApprovalDeniedException('Payment source changed; reload before reviewing it.');
        }
        if ($bill !== null) {
            (new Vendor())->setConnection($candidate->getConnectionName())->newQuery()->whereKey($bill->vendor_id)->lockForUpdate()->firstOrFail();
        }

        return $source;
    }
}

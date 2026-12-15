<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use Illuminate\Support\Facades\DB;

class ProcurementService
{
    public function createPurchaseOrderFromRequest(PurchaseRequest $request): PurchaseOrder
    {
        return DB::transaction(function () use ($request): PurchaseOrder {
            $request = PurchaseRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            if ($request->approval_status !== 'approved') {
                throw new \DomainException('Only an approved purchase request can become a purchase order.');
            }
            if ($request->purchaseOrder()->exists()) {
                throw new \DomainException('This request already has a purchase order.');
            }

            app(ApprovalService::class)->assertApproved($request);

            $po = PurchaseOrder::create([
                'supplier_id' => $request->supplier_id,
                'purchase_request_id' => $request->id,
                'po_number' => PurchaseOrder::generatePoNumber(),
                'order_date' => today(),
                'status' => 'draft',
                'total_amount' => $request->total_amount,
                'team_id' => $request->team_id,
            ]);

            if (! $po->exists) {
                throw new \DomainException('The purchase order draft could not be saved.');
            }

            foreach ($request->items as $item) {
                $line = $po->items()->create([
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'total_price' => $item->total_price,
                ]);
                if (! $line->exists) {
                    throw new \DomainException('A purchase order line could not be saved.');
                }
            }

            return $po;
        });
    }
}

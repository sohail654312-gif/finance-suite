<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Team;
use App\Models\Transaction;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function __construct(protected InventoryValuationService $valuationService) {}

    /**
     * Acting user's current team, or -1 (matches no row — team ids are positive)
     * so a tenantless caller gets an empty result instead of leaking every
     * team's items via team_id IS NULL. Mirrors GeneralLedgerService.
     */
    private function scopedTeamId(): int
    {
        return PersistedTeamAccess::selectedTeamId() ?? -1;
    }

    /** Links a stock movement to already-recorded evidence without posting to the ledger. */
    public function createInventoryTransaction(
        Transaction $transaction,
        InventoryItem $item,
        int $quantity,
        float $unitPrice,
        string $type
    ): InventoryTransaction {
        if (! in_array($type, ['purchase', 'sale'], true) || $quantity < 1 || $quantity > 2_147_483_647
            || ! is_finite($unitPrice) || $unitPrice < 0 || $unitPrice > 999_999_999_999.99
            || abs($unitPrice - round($unitPrice, 2)) > 0.00000001) {
            throw new DomainException('Stock import requires purchase or sale, whole units and a non-negative unit cost to cents.');
        }

        return DB::transaction(function () use ($transaction, $item, $quantity, $unitPrice, $type): InventoryTransaction {
            $teamId = PersistedTeamAccess::requireWritableTeamId();
            $team = Team::query()->whereKey($teamId)->lockForUpdate()->first();
            abort_unless($team !== null && PersistedTeamAccess::selectedTeamId(write: true) === $teamId, 403);

            $source = Transaction::query()->where('team_id', $teamId)->whereKey($transaction->getKey())->lockForUpdate()->first();
            $stock = InventoryItem::query()->where('team_id', $teamId)->whereKey($item->getKey())->lockForUpdate()->first();
            abort_unless($source !== null && $stock !== null, 403);

            $date = $source->transaction_date?->toDateString();
            if ($source->status !== 'posted' || $date === null || $date > today()->toDateString()
                || ($team->books_locked_before !== null && $date < $team->books_locked_before->toDateString())) {
                throw new DomainException('Stock import requires a posted transaction in an open period.');
            }
            if (! $stock->is_active || ! in_array($stock->valuation_method, ['fifo', 'lifo', 'average'], true)) {
                throw new DomainException('Stock import requires an active item with a supported valuation method.');
            }

            $stored = InventoryTransaction::query()->where('inventory_item_id', $stock->getKey())
                ->where('transaction_id', $source->getKey())->lockForUpdate()->first();
            if ($stored !== null) {
                if ($stored->transaction_type !== $type || $stored->quantity !== $quantity
                    || (string) $stored->unit_price !== number_format($unitPrice, 2, '.', '')) {
                    throw new DomainException('A different stock movement is already linked to this source and item.');
                }

                return $stored;
            }
            if ($type === 'sale' && ($quantity > $stock->current_quantity
                || (in_array($stock->valuation_method, ['fifo', 'lifo'], true)
                    && InventoryCostLayer::where('inventory_item_id', $stock->getKey())->where('quantity', '>', 0)
                        ->whereDate('purchase_date', '<=', $date)->sum('quantity') < $quantity))) {
                throw new DomainException('Existing stock and dated cost layers must cover the sale.');
            }

            $change = $type === 'sale' ? -$quantity : $quantity;
            if ($stock->current_quantity + $change > 2_147_483_647) {
                throw new DomainException('The resulting stock quantity is outside the supported range.');
            }

            $inventoryTx = InventoryTransaction::create([
                'inventory_item_id' => $stock->getKey(),
                'transaction_id' => $source->getKey(),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'transaction_type' => $type,
            ]);
            if (! $inventoryTx->exists) {
                throw new DomainException('The stock movement could not be saved.');
            }

            if ($type === 'purchase') {
                $layer = InventoryCostLayer::create([
                    'inventory_item_id' => $stock->getKey(),
                    'quantity' => $quantity,
                    'unit_cost' => $unitPrice,
                    'purchase_date' => $date,
                ]);
                if (! $layer->exists) {
                    throw new DomainException('The purchase cost layer could not be saved.');
                }
                if ($stock->valuation_method === 'average') {
                    $this->valuationService->updateAverageCost($stock, $quantity, $unitPrice);
                }
            } else {
                $inventoryTx->setRelation('inventoryItem', $stock);
                $cost = $this->valuationService->calculateCostOfGoodsSold($inventoryTx, $date);
                if ($cost === null || ! $inventoryTx->update(['cost_of_goods_sold' => $cost])) {
                    throw new DomainException('The sale cost could not be saved.');
                }
            }

            $stock->current_quantity += $change;
            if (! $stock->save()) {
                throw new DomainException('The stock quantity could not be saved.');
            }

            return $inventoryTx;
        });
    }

    public function checkLowStock()
    {
        return InventoryItem::where('team_id', $this->scopedTeamId())
            ->where('is_active', true)
            ->whereColumn('current_quantity', '<=', 'reorder_point')
            ->get();
    }

    public function getInventoryValue()
    {
        return InventoryItem::where('team_id', $this->scopedTeamId())
            ->where('is_active', true)
            ->get()
            ->sum(fn (InventoryItem $item) => $this->valuationService->getInventoryValuation($item));
    }

    public function getInventoryReport()
    {
        return InventoryItem::where('team_id', $this->scopedTeamId())
            ->where('is_active', true)
            ->get()
            ->map(fn (InventoryItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity' => $item->current_quantity,
                'valuation_method' => $item->valuation_method,
                'total_value' => $this->valuationService->getInventoryValuation($item),
            ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Records stock movements and prepares (but never posts) a COGS journal.
 */
class InventoryMovementService
{
    public function __construct(
        private readonly InventoryValuationService $valuation,
        private readonly InventoryPostingService $posting,
    ) {}

    public function recordPurchase(InventoryItem $item, int $quantity, float $unitCost): InventoryCostLayer
    {
        return DB::transaction(function () use ($item, $quantity, $unitCost): InventoryCostLayer {
            [$date, $stock] = $this->lockedMovementContext($item);
            if ($quantity < 1 || ! is_finite($unitCost) || $unitCost < 0) {
                throw new DomainException('Enter a positive whole quantity and a non-negative unit cost.');
            }

            $layer = InventoryCostLayer::create([
                'inventory_item_id' => $stock->getKey(),
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'purchase_date' => $date,
            ]);

            // Weighted average uses the pre-purchase quantity.
            $this->valuation->updateAverageCost($stock, $quantity, $unitCost);
            $stock->updateQuantity($quantity);

            return $layer;
        });
    }

    /** @return array{cogs: float, journal_entry: JournalEntry} */
    public function recordSale(InventoryItem $item, int $quantity, Account $cogsExpense): array
    {
        return DB::transaction(function () use ($item, $quantity, $cogsExpense): array {
            [$date, $stock] = $this->lockedMovementContext($item);
            $accounts = Account::query()->where('team_id', $stock->getAttribute('team_id'))->where('is_active', true);
            $expense = (clone $accounts)->whereKey($cogsExpense->getKey())->where('account_type', 'expense')->first();
            $asset = (clone $accounts)->whereKey($stock->account_id)->where('account_type', 'asset')->first();
            abort_unless($expense !== null && $asset !== null, 403);

            if ($quantity < 1 || $quantity > $stock->current_quantity) {
                throw new DomainException('The requested quantity is not available.');
            }
            if (in_array($stock->valuation_method, ['fifo', 'lifo'], true)
                && InventoryCostLayer::where('inventory_item_id', $stock->getKey())->where('quantity', '>', 0)
                    ->whereDate('purchase_date', '<=', $date)->sum('quantity') < $quantity) {
                throw new DomainException('Recorded cost layers do not cover the requested quantity.');
            }

            $sale = new InventoryTransaction(['inventory_item_id' => $stock->getKey(), 'quantity' => $quantity]);
            $sale->setRelation('inventoryItem', $stock);
            $cost = $this->valuation->calculateCostOfGoodsSold($sale, $date);
            if ($cost === null) {
                throw new DomainException('The inventory valuation method is not supported.');
            }

            $stock->updateQuantity(-$quantity);
            $entry = $this->posting->postCogs($stock, (float) $cost, $expense, $date);

            return ['cogs' => (float) $cost, 'journal_entry' => $entry];
        });
    }

    /** @return array{string, InventoryItem} */
    private function lockedMovementContext(InventoryItem $item): array
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        $team = Team::query()->whereKey($teamId)->lockForUpdate()->first();
        abort_unless($team !== null && PersistedTeamAccess::selectedTeamId(write: true) === $teamId, 403);

        $stock = InventoryItem::query()->where('team_id', $teamId)->whereKey($item->getKey())->lockForUpdate()->first();
        abort_unless($stock !== null, 403);
        if (! $stock->is_active) {
            throw new DomainException('Inventory movements require an active item.');
        }

        $date = now()->toDateString();
        $cutoff = $team->books_locked_before?->toDateString();
        if ($cutoff !== null && $date < $cutoff) {
            throw new DomainException("Cannot record inventory dated {$date}: the books are closed before {$cutoff}.");
        }

        return [$date, $stock];
    }
}

<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-15 12:00:00'));
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $this->stockAccount = Account::factory()->create(['team_id' => $this->team->id, 'account_type' => 'asset']);
    $this->inventory = InventoryItem::factory()->create(['team_id' => $this->team->id, 'account_id' => $this->stockAccount->id, 'valuation_method' => 'average', 'current_quantity' => 0]);
});

function stockImportTransaction(object $test, string $date = '2026-12-10', string $status = 'posted'): Transaction
{
    return Transaction::factory()->create(['team_id' => $test->team->id, 'account_id' => $test->stockAccount->id,
        'transaction_date' => $date, 'status' => $status, 'amount' => '18.20']);
}

it('links posted purchases and sales once and keeps their distinct financial records unchanged', function (): void {
    $purchase = stockImportTransaction($this, '2026-12-10');
    $sale = stockImportTransaction($this, '2026-12-12');
    $service = app(InventoryService::class);
    $purchaseBefore = $purchase->fresh()->getRawOriginal();
    $saleBefore = $sale->fresh()->getRawOriginal();
    $receipt = $service->createInventoryTransaction($purchase, $this->inventory, 4, 7.25, 'purchase');
    expect($service->createInventoryTransaction($purchase, $this->inventory, 4, 7.25, 'purchase')->getKey())->toBe($receipt->getKey())
        ->and($this->inventory->fresh()->average_cost)->toBe('7.25')
        ->and(InventoryCostLayer::sole()->purchase_date->toDateString())->toBe('2026-12-10');
    expect(fn () => $service->createInventoryTransaction($purchase, $this->inventory, 3, 7.25, 'purchase'))->toThrow(DomainException::class, 'already linked');
    $issued = $service->createInventoryTransaction($sale, $this->inventory, 2, 9.10, 'sale');
    expect((float) $issued->fresh()->cost_of_goods_sold)->toBe(14.50)
        ->and($this->inventory->fresh()->current_quantity)->toBe(2)
        ->and(InventoryTransaction::count())->toBe(2)
        ->and($purchase->fresh()->getRawOriginal())->toBe($purchaseBefore)
        ->and($sale->fresh()->getRawOriginal())->toBe($saleBefore)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('leaves stock unchanged for unposted, future or closed-period financial sources', function (string $date, string $status): void {
    $source = stockImportTransaction($this, $date, $status);
    $this->team->update(['books_locked_before' => '2026-12-10']);
    expect(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, 4, 7.25, 'purchase'))
        ->toThrow(DomainException::class, 'open period')
        ->and($this->inventory->fresh()->current_quantity)->toBe(0)
        ->and(InventoryTransaction::count())->toBe(0);
})->with([['2026-12-09', 'posted'], ['2026-12-16', 'posted'], ['2026-12-10', 'pending']]);

it('rejects an unbacked sale and does not leave a receipt when the final item update fails', function (): void {
    $source = stockImportTransaction($this);
    $service = app(InventoryService::class);
    expect(fn () => $service->createInventoryTransaction($source, $this->inventory, 1, 7.25, 'sale'))
        ->toThrow(DomainException::class, 'cost layers must cover the sale');
    Event::listen('eloquent.saving: '.InventoryItem::class, fn (InventoryItem $item): ?bool => $item->isDirty('current_quantity') ? false : null);
    expect(fn () => $service->createInventoryTransaction($source, $this->inventory, 2, 7.25, 'purchase'))
        ->toThrow(DomainException::class, 'stock quantity could not be saved')
        ->and(InventoryTransaction::count())->toBe(0)
        ->and(InventoryCostLayer::count())->toBe(0)
        ->and($this->inventory->fresh()->average_cost)->toBe('0.00')
        ->and($this->inventory->fresh()->current_quantity)->toBe(0);
});

it('does not accept a quantity, price, or adjustment whose ledger meaning is unsupported', function (int $quantity, float $price, string $type): void {
    $source = stockImportTransaction($this);
    expect(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, $quantity, $price, $type))
        ->toThrow(DomainException::class, 'requires purchase or sale')
        ->and($this->inventory->fresh()->current_quantity)->toBe(0)
        ->and(InventoryTransaction::count())->toBe(0);
})->with([[0, 1.50, 'purchase'], [2, 1.505, 'purchase'], [2, 1.50, 'adjustment']]);

it('does not advance the stock import if persisting its weighted-average cost is refused', function (): void {
    $source = stockImportTransaction($this);
    Event::listen('eloquent.saving: '.InventoryItem::class, fn (InventoryItem $item): ?bool => $item->isDirty('average_cost') ? false : null);
    expect(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, 2, 7.25, 'purchase'))
        ->toThrow(DomainException::class, 'weighted-average stock cost could not be saved')
        ->and(InventoryTransaction::count())->toBe(0)
        ->and(InventoryCostLayer::count())->toBe(0)
        ->and($this->inventory->fresh()->current_quantity)->toBe(0);
});

it('requires an active accounting assignment for the selected workspace without any change to stock', function (): void {
    $source = stockImportTransaction($this);
    $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
    $this->team->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());
    expect(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, 2, 7.25, 'purchase'))
        ->toThrow(HttpException::class)
        ->and(InventoryTransaction::count())->toBe(0)
        ->and(InventoryCostLayer::count())->toBe(0);
});

it('does not turn an undated posting into a dated movement or create a future cost layer', function (): void {
    $source = Transaction::factory()->create(['team_id' => $this->team->id, 'account_id' => $this->stockAccount->id,
        'transaction_date' => null, 'status' => 'posted', 'amount' => '18.20']);
    expect($source->fresh()->transaction_date)->toBeNull()
        ->and(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, 2, 7.25, 'purchase'))
        ->toThrow(DomainException::class, 'open period')
        ->and(InventoryTransaction::count())->toBe(0)
        ->and(InventoryCostLayer::count())->toBe(0)
        ->and($this->inventory->fresh()->current_quantity)->toBe(0);
    Http::assertNothingSent();
});

it('leaves an inactive item or a quantity outside the storage range unchanged', function (bool $active, int $stock, string $reason): void {
    $this->inventory->update(['is_active' => $active, 'current_quantity' => $stock]);
    $source = stockImportTransaction($this);
    expect(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, 1, 7.25, 'purchase'))
        ->toThrow(DomainException::class, $reason)
        ->and(InventoryTransaction::count())->toBe(0)
        ->and(InventoryCostLayer::count())->toBe(0)
        ->and($this->inventory->fresh()->current_quantity)->toBe($stock);
})->with([[false, 0, 'active item'], [true, 2_147_483_647, 'outside the supported range']]);

it('keeps every prior balance when creating a stock movement or its cost layer is refused', function (string $stage): void {
    $source = stockImportTransaction($this);
    $sourceBefore = $source->fresh()->getRawOriginal();
    $itemBefore = $this->inventory->fresh()->getRawOriginal();
    $expected = match ($stage) {
        'movement' => 'stock movement could not be saved',
        'purchase layer' => 'purchase cost layer could not be saved',
    };
    $type = $stage === 'movement' ? InventoryTransaction::class : InventoryCostLayer::class;
    Event::listen('eloquent.creating: '.$type, static fn (): bool => false);

    expect(fn () => app(InventoryService::class)->createInventoryTransaction($source, $this->inventory, 2, 7.25, 'purchase'))
        ->toThrow(DomainException::class, $expected)
        ->and(InventoryTransaction::count())->toBe(0)
        ->and(InventoryCostLayer::count())->toBe(0)
        ->and($source->fresh()->getRawOriginal())->toBe($sourceBefore)
        ->and($this->inventory->fresh()->getRawOriginal())->toBe($itemBefore)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with(['movement', 'purchase layer']);

it('restores the actual FIFO layer and inventory quantity if a computed sale cost cannot be saved', function (): void {
    $this->inventory->update(['valuation_method' => 'fifo']);
    $service = app(InventoryService::class);
    $purchase = stockImportTransaction($this);
    $service->createInventoryTransaction($purchase, $this->inventory, 4, 7.25, 'purchase');
    $sale = stockImportTransaction($this, '2026-12-11');
    $saleBefore = $sale->fresh()->getRawOriginal();
    $layerBefore = InventoryCostLayer::sole()->getRawOriginal();
    Event::listen('eloquent.updating: '.InventoryTransaction::class, static fn (InventoryTransaction $movement): ?bool => $movement->isDirty('cost_of_goods_sold') ? false : null);

    expect(fn () => $service->createInventoryTransaction($sale, $this->inventory, 2, 9.50, 'sale'))
        ->toThrow(DomainException::class, 'sale cost could not be saved')
        ->and($this->inventory->fresh()->current_quantity)->toBe(4)
        ->and(InventoryCostLayer::sole()->getRawOriginal())->toBe($layerBefore)
        ->and(InventoryTransaction::sole()->transaction_type)->toBe('purchase')
        ->and($sale->fresh()->getRawOriginal())->toBe($saleBefore)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

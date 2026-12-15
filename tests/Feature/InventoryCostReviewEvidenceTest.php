<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\InventoryMovementService;
use App\Services\InventoryService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-15 12:00:00'));
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($this->owner);
    $this->actingAs($this->owner->fresh());
});

it('selects the correct dated same-day cost layer without posting its draft journal', function (string $method, string $cost, int $firstLeft, int $secondLeft): void {
    $asset = Account::factory()->create(['team_id' => $this->team->id, 'account_type' => 'asset', 'normal_balance' => 'debit']);
    $cogs = Account::factory()->create(['team_id' => $this->team->id, 'account_type' => 'expense', 'normal_balance' => 'debit']);
    $item = InventoryItem::factory()->create([
        'team_id' => $this->team->id, 'account_id' => $asset->id, 'valuation_method' => $method, 'current_quantity' => 6,
    ]);
    $layers = collect([['2026-12-15', '2.00'], ['2026-12-15', '3.00'], ['2026-12-16', '99.00']])
        ->map(fn ($row) => InventoryCostLayer::create([
            'inventory_item_id' => $item->id, 'purchase_date' => $row[0], 'unit_cost' => $row[1], 'quantity' => 2,
        ]));
    expect(fn () => app(InventoryMovementService::class)->recordSale($item, 5, $cogs))
        ->toThrow(DomainException::class, 'Recorded cost layers')
        ->and(JournalEntry::count())->toBe(0)
        ->and($item->fresh()->current_quantity)->toBe(6);

    $result = app(InventoryMovementService::class)->recordSale($item, 1, $cogs);
    expect($result['journal_entry']->fresh()->is_posted)->toBeFalse()
        ->and((float) $result['journal_entry']->total_debits)->toBe((float) $cost)
        ->and((int) $layers[0]->fresh()->quantity)->toBe($firstLeft)
        ->and((int) $layers[1]->fresh()->quantity)->toBe($secondLeft)
        ->and((int) $layers[2]->fresh()->quantity)->toBe(2)
        ->and($item->fresh()->current_quantity)->toBe(5);
    Http::assertNothingSent();
})->with([['fifo', '2.00', 1, 2], ['lifo', '3.00', 2, 1]]);

it('keeps low-stock and valuation previews scoped to active inventory and effective workspace membership', function (): void {
    $item = InventoryItem::factory()->create([
        'team_id' => $this->team->id, 'valuation_method' => 'average', 'current_quantity' => 2,
        'reorder_point' => 2, 'average_cost' => '14.15', 'is_active' => true,
    ]);
    InventoryItem::factory()->create([
        'team_id' => $this->team->id, 'valuation_method' => 'average', 'current_quantity' => 2,
        'reorder_point' => 3, 'average_cost' => '100.00', 'is_active' => false,
    ]);
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    InventoryItem::factory()->create(['team_id' => $other->id, 'valuation_method' => 'average', 'current_quantity' => 2, 'average_cost' => '777.00']);
    $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
    $this->team->users()->attach($viewer, ['role' => 'viewer', 'effective_until' => now()->addMinute()]);
    $this->actingAs($viewer->fresh());
    $report = app(InventoryService::class);
    expect($report->checkLowStock()->modelKeys())->toBe([$item->id])
        ->and((float) $report->getInventoryValue())->toBe(28.30)
        ->and($report->getInventoryReport()->sole())->toMatchArray([
            'id' => $item->id, 'sku' => $item->sku, 'quantity' => 2, 'total_value' => 28.30,
        ]);

    $this->travel(2)->minutes();
    expect($report->checkLowStock())->toBeEmpty()
        ->and($report->getInventoryValue())->toBe(0)
        ->and($report->getInventoryReport())->toBeEmpty();
    Http::assertNothingSent();
});

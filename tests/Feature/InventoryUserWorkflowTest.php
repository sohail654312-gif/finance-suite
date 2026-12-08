<?php

declare(strict_types=1);

use App\Filament\App\Resources\InventoryItems\Pages\EditInventoryItem;
use App\Filament\App\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Models\Account;
use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('records stock movements through the inventory actions and keeps an excessive sale out of the quantity and cost layers', function (string $method, string $cost, string $stockValue): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $this->travelTo(new DateTimeImmutable('2026-11-01T00:00:00Z'));
    $asset = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $expense = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'expense', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $item = InventoryItem::factory()->create(['team_id' => $team->getKey(), 'name' => 'Synthetic inventory item',
        'account_id' => $asset->getKey(), 'valuation_method' => $method, 'current_quantity' => 0]);
    Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
        ->fillForm(['description' => 'Synthetic catalog description'])->call('save')->assertHasNoFormErrors();
    expect($item->fresh()->description)->toBe('Synthetic catalog description');

    Livewire::test(ListInventoryItems::class)->callTableAction('recordPurchase', $item, data: ['quantity' => 2, 'unit_cost' => '4.06'])
        ->assertNotified('Purchase recorded');
    $this->travel(1)->day();
    Livewire::test(ListInventoryItems::class)->callTableAction('recordPurchase', $item->fresh(), data: ['quantity' => 2, 'unit_cost' => '6.08'])
        ->assertNotified('Purchase recorded');
    expect($item->fresh()->current_quantity)->toBe(4)->and($item->fresh()->average_cost)->toBe('5.07');
    $layers = fn (): array => InventoryCostLayer::query()->where('inventory_item_id', $item->getKey())->orderBy('id')->get()->toArray();
    $before = $layers();
    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $item->fresh(), data: [
        'quantity' => 5, 'cogs_account_id' => $expense->getKey(),
    ])->assertHasActionErrors(['quantity']);
    expect($layers())->toBe($before)->and($item->fresh()->current_quantity)->toBe(4)->and(JournalEntry::count())->toBe(0);

    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $item->fresh(), data: [
        'quantity' => 2, 'cogs_account_id' => $expense->getKey(),
    ])->assertHasNoActionErrors();
    $entry = JournalEntry::query()->where('team_id', $team->getKey())->sole();
    expect($item->fresh()->current_quantity)->toBe(2)->and($entry->isBalanced())->toBeTrue()
        ->and($entry->lines()->where('account_id', $expense->getKey())->sole()->debit_amount)->toBe($cost)
        ->and($entry->lines()->where('account_id', $asset->getKey())->sole()->credit_amount)->toBe($cost)
        ->and((bool) $entry->is_posted)->toBeFalse()->and($expense->fresh()->balance)->toBe('0.00');
    $entry->post();
    expect($expense->fresh()->balance)->toBe($cost)
        ->and(number_format((float) app(InventoryService::class)->getInventoryReport()->sole()['total_value'], 2, '.', ''))->toBe($stockValue);
})->with([
    'first-in first-out' => ['fifo', '8.12', '12.16'],
    'weighted average' => ['average', '10.14', '10.14'],
]);

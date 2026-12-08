<?php

declare(strict_types=1);

use App\Filament\App\Resources\InventoryItems\Pages\CreateInventoryItem;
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
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('records inventory purchases and sales and reconciles the posted cost journals to remaining stock', function (string $method, string $cost, string $stockValue, string $nextCost, string $endingValue): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $this->travelTo(new DateTimeImmutable('2026-11-01T00:00:00Z'));
    $asset = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $expense = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'expense', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $equity = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'equity', 'normal_balance' => 'credit', 'balance' => '0.00']);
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

    $opening = JournalEntry::factory()->create([
        'team_id' => $team->getKey(), 'user_id' => $owner->getKey(), 'entry_type' => 'general',
        'entry_date' => now()->toDateString(), 'memo' => 'Synthetic inventory opening from both cost layers',
    ]);
    $opening->lines()->createMany([
        ['account_id' => $asset->getKey(), 'debit_amount' => '20.28', 'credit_amount' => '0.00'],
        ['account_id' => $equity->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '20.28'],
    ]);
    $opening->post();

    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $item->fresh(), data: [
        'quantity' => 2, 'cogs_account_id' => $expense->getKey(),
    ])->assertHasNoActionErrors()->assertNotified(
        Notification::make()->title('Sale recorded')->body('COGS journal prepared: '.$cost)->success()
    );
    $entry = JournalEntry::query()->where('team_id', $team->getKey())->where('is_posted', false)->sole();
    expect($item->fresh()->current_quantity)->toBe(2)->and($entry->isBalanced())->toBeTrue()
        ->and($entry->lines()->where('account_id', $expense->getKey())->sole()->debit_amount)->toBe($cost)
        ->and($entry->lines()->where('account_id', $asset->getKey())->sole()->credit_amount)->toBe($cost)
        ->and((bool) $entry->is_posted)->toBeFalse()->and($expense->fresh()->balance)->toBe('0.00')
        ->and($asset->fresh()->balance)->toBe('20.28');
    $entry->post();
    expect($expense->fresh()->balance)->toBe($cost)
        ->and($asset->fresh()->balance)->toBe($stockValue)
        ->and(number_format((float) app(InventoryService::class)->getInventoryReport()->sole()['total_value'], 2, '.', ''))->toBe($stockValue);

    $beforeRetry = $entry->fresh()->load('lines')->toArray();
    expect(fn () => $entry->post())->toThrow(DomainException::class, 'Journal entry is already posted.');
    expect($entry->fresh()->load('lines')->toArray())->toBe($beforeRetry)
        ->and($expense->fresh()->balance)->toBe($cost)->and($asset->fresh()->balance)->toBe($stockValue);

    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $item->fresh(), data: [
        'quantity' => 1, 'cogs_account_id' => $expense->getKey(),
    ])->assertHasNoActionErrors();
    $second = JournalEntry::query()->where('team_id', $team->getKey())->where('is_posted', false)->sole();
    expect($second->isBalanced())->toBeTrue()
        ->and($second->lines()->where('account_id', $expense->getKey())->sole()->debit_amount)->toBe($nextCost)
        ->and($second->lines()->where('account_id', $asset->getKey())->sole()->credit_amount)->toBe($nextCost);
    $second->post();
    expect($item->fresh()->current_quantity)->toBe(1)
        ->and($asset->fresh()->balance)->toBe($endingValue)
        ->and($expense->fresh()->balance)->toBe(bcadd($cost, $nextCost, 2))
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(3)
        ->and(number_format((float) app(InventoryService::class)->getInventoryReport()->sole()['total_value'], 2, '.', ''))->toBe($endingValue);

    $afterSecondSale = $layers();
    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $item->fresh(), data: [
        'quantity' => 2, 'cogs_account_id' => $expense->getKey(),
    ])->assertHasActionErrors(['quantity']);
    expect($layers())->toBe($afterSecondSale)->and($item->fresh()->current_quantity)->toBe(1)
        ->and(JournalEntry::count())->toBe(3)->and($asset->fresh()->balance)->toBe($endingValue);
})->with([
    'first-in first-out' => ['fifo', '8.12', '12.16', '6.08', '6.08'],
    'weighted average' => ['average', '10.14', '10.14', '5.07', '5.07'],
]);

it('keeps received stock when the catalog item leaves active inventory reports', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $asset = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $form = [
        'name' => 'Synthetic reorder item', 'sku' => 'SYNTHETIC-REORDER', 'account_id' => $asset->getKey(),
        'current_quantity' => 0, 'reorder_point' => 3, 'unit_price' => '5.13', 'valuation_method' => 'fifo',
    ];
    Livewire::test(CreateInventoryItem::class)->fillForm($form)->call('create')->assertHasNoFormErrors();
    $item = InventoryItem::query()->sole();
    Livewire::test(CreateInventoryItem::class)->fillForm($form)->call('create')->assertHasFormErrors(['sku' => 'unique']);
    expect(InventoryItem::count())->toBe(1)->and($item->team_id)->toBe($team->getKey())
        ->and($item->fresh()->current_quantity)->toBe(0);

    Livewire::test(ListInventoryItems::class)->callTableAction('recordPurchase', $item, data: [
        'quantity' => 3, 'unit_cost' => '4.06',
    ])->assertNotified('Purchase recorded');
    $inventory = app(InventoryService::class);
    $layer = InventoryCostLayer::query()->where('inventory_item_id', $item->getKey())->sole();
    expect($item->fresh()->needsReorder())->toBeTrue()
        ->and($inventory->checkLowStock()->modelKeys())->toBe([$item->getKey()])
        ->and(number_format((float) $inventory->getInventoryValue(), 2, '.', ''))->toBe('12.18');

    Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
        ->fillForm(['is_active' => false])->call('save')->assertHasNoFormErrors();
    expect($item->fresh()->is_active)->toBeFalse()->and($item->fresh()->current_quantity)->toBe(3)
        ->and($layer->fresh()->getRawOriginal())->toBe($layer->getRawOriginal())
        ->and($inventory->getInventoryReport())->toBeEmpty()->and($inventory->checkLowStock())->toBeEmpty()
        ->and($asset->fresh()->balance)->toBe('0.00')->and(JournalEntry::count())->toBe(0);
});

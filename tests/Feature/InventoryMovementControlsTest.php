<?php

declare(strict_types=1);

use App\Filament\App\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Models\Account;
use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\InventoryMovementService;
use App\Services\InventoryPostingService;
use App\Services\InventoryValuationService;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $teams = app(TeamManagementService::class);
    $this->owner = User::factory()->create();
    $this->team = $teams->createPersonalTeamForUser($this->owner);
    $this->otherTeam = $teams->createPersonalTeamForUser(User::factory()->create());

    $this->actingAs($this->owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->team);
    $this->travelTo(new DateTimeImmutable('2026-12-10T10:00:00Z'));

    $this->asset = Account::factory()->create(['team_id' => $this->team->id, 'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $this->expense = Account::factory()->create(['team_id' => $this->team->id, 'account_type' => 'expense', 'normal_balance' => 'debit', 'balance' => '0.00']);
    $this->item = InventoryItem::factory()->create(['team_id' => $this->team->id, 'account_id' => $this->asset->id, 'current_quantity' => 5]);
    $this->layer = InventoryCostLayer::create(['inventory_item_id' => $this->item->id, 'quantity' => 5, 'unit_cost' => '4.06', 'purchase_date' => '2026-12-09']);
});

it('rejects both purchase and sale in closed books and permits movement on the cutoff date', function (): void {
    $this->team->update(['books_locked_before' => '2026-12-11']);
    Livewire::test(ListInventoryItems::class)->callTableAction('recordPurchase', $this->item, data: ['quantity' => 2, 'unit_cost' => '6.08'])
        ->assertNotified('Purchase not recorded');
    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $this->item, data: ['quantity' => 2, 'cogs_account_id' => $this->expense->id])
        ->assertNotified('Sale not recorded');

    expect($this->item->fresh()->current_quantity)->toBe(5)->and($this->layer->fresh()->quantity)->toBe(5)
        ->and(InventoryCostLayer::count())->toBe(1)->and(JournalEntry::count())->toBe(0)
        ->and($this->asset->fresh()->balance)->toBe('0.00')->and($this->expense->fresh()->balance)->toBe('0.00');

    $this->travel(1)->day();
    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $this->item, data: ['quantity' => 2, 'cogs_account_id' => $this->expense->id])
        ->assertHasNoActionErrors()->assertNotified('Sale recorded');
    $entry = JournalEntry::query()->sole();
    expect($entry->entry_date->toDateString())->toBe('2026-12-11')
        ->and((int) $entry->team_id)->toBe((int) $this->team->id)
        ->and($entry->is_posted)->toBeFalse()->and($entry->lines()->sum('debit_amount'))->toEqual(8.12)
        ->and($this->item->fresh()->current_quantity)->toBe(3)->and($this->layer->fresh()->quantity)->toBe(3)
        ->and($this->asset->fresh()->balance)->toBe('0.00')->and($this->expense->fresh()->balance)->toBe('0.00');
});

it('refuses inventory writes by a viewer or into another workspace', function (): void {
    $otherItem = InventoryItem::factory()->create(['team_id' => $this->otherTeam->id, 'current_quantity' => 4]);
    $foreignExpense = Account::factory()->create(['team_id' => $this->otherTeam->id, 'account_type' => 'expense']);
    $service = app(InventoryMovementService::class);
    expect(fn () => $service->recordPurchase($otherItem, 2, 3.0))->toThrow(HttpException::class);
    expect(fn () => $service->recordSale($this->item, 2, $foreignExpense))->toThrow(HttpException::class);

    $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
    DB::table('team_user')->insert(['team_id' => $this->team->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
    $this->actingAs($viewer);
    Livewire::test(ListInventoryItems::class)->assertTableActionHidden('recordPurchase', $this->item)
        ->assertTableActionHidden('recordSale', $this->item);
    expect(fn () => $service->recordPurchase($this->item, 2, 3.0))->toThrow(HttpException::class);
    expect(fn () => $service->recordSale($this->item, 2, $this->expense))->toThrow(HttpException::class);
    expect($this->item->fresh()->current_quantity)->toBe(5)->and($this->layer->fresh()->quantity)->toBe(5)
        ->and($otherItem->fresh()->current_quantity)->toBe(4)->and(InventoryCostLayer::count())->toBe(1)->and(JournalEntry::count())->toBe(0);
});

it('rolls back stock and cost layers if the draft journal cannot be prepared', function (): void {
    $this->mock(InventoryPostingService::class)->shouldReceive('postCogs')->once()->andThrow(new RuntimeException('Synthetic journal failure'));
    expect(fn () => app(InventoryMovementService::class)->recordSale($this->item, 2, $this->expense))
        ->toThrow(RuntimeException::class, 'Synthetic journal failure');
    expect($this->item->fresh()->current_quantity)->toBe(5)->and($this->layer->fresh()->quantity)->toBe(5)
        ->and(JournalEntry::count())->toBe(0);
});

it('checks current stock from the database before recording a second sale by an accountant', function (): void {
    $accountant = User::factory()->create(['current_team_id' => $this->team->id]);
    DB::table('team_user')->insert(['team_id' => $this->team->id, 'user_id' => $accountant->id, 'role' => 'accountant']);
    $this->actingAs($accountant);
    $service = app(InventoryMovementService::class);
    $staleItem = $this->item->fresh();

    $result = $service->recordSale($this->item, 4, $this->expense);
    expect($result['journal_entry']->fresh()->is_posted)->toBeFalse()
        ->and((int) $result['journal_entry']->user_id)->toBe((int) $accountant->id)
        ->and($result['cogs'])->toBe(16.24);
    expect(fn () => $service->recordSale($staleItem, 2, $this->expense))
        ->toThrow(DomainException::class, 'The requested quantity is not available.');

    expect($this->item->fresh()->current_quantity)->toBe(1)->and($this->layer->fresh()->quantity)->toBe(1)
        ->and(JournalEntry::count())->toBe(1);
});

it('does not understate COGS when stock exists without enough recorded cost layers', function (): void {
    $this->layer->update(['quantity' => 1]);
    $service = app(InventoryMovementService::class);
    expect(fn () => $service->recordSale($this->item, 2, $this->expense))
        ->toThrow(DomainException::class, 'Recorded cost layers do not cover the requested quantity.');
    expect($this->item->fresh()->current_quantity)->toBe(5)
        ->and($this->layer->fresh()->quantity)->toBe(1)->and(JournalEntry::count())->toBe(0);
});

it('refuses invalid quantities, invalid price, and inactive items without creating stock', function (): void {
    $service = app(InventoryMovementService::class);
    expect(fn () => $service->recordPurchase($this->item, 0, 4.0))->toThrow(DomainException::class)
        ->and(fn () => $service->recordPurchase($this->item, 1, -4.0))->toThrow(DomainException::class)
        ->and(fn () => $service->recordPurchase($this->item, 1, INF))->toThrow(DomainException::class);

    $this->item->update(['is_active' => false]);
    expect(fn () => $service->recordPurchase($this->item, 2, 4.0))
        ->toThrow(DomainException::class, 'Inventory movements require an active item.');
    expect($this->item->fresh()->current_quantity)->toBe(5)->and($this->layer->fresh()->quantity)->toBe(5)
        ->and(InventoryCostLayer::count())->toBe(1)->and(JournalEntry::count())->toBe(0);
});

it('keeps the stock ledger intact when valuation cannot derive a cost for the available quantity', function (): void {
    $this->mock(InventoryValuationService::class)->shouldReceive('calculateCostOfGoodsSold')->once()->andReturnNull();
    $this->mock(InventoryPostingService::class)->shouldNotReceive('postCogs');
    expect(fn () => app(InventoryMovementService::class)->recordSale($this->item, 2, $this->expense))
        ->toThrow(DomainException::class, 'inventory valuation method is not supported')
        ->and($this->item->fresh()->current_quantity)->toBe(5)
        ->and($this->layer->fresh()->quantity)->toBe(5)
        ->and($this->asset->fresh()->balance)->toBe('0.00')
        ->and($this->expense->fresh()->balance)->toBe('0.00')
        ->and(JournalEntry::count())->toBe(0);
});

<?php

declare(strict_types=1);

use App\Filament\App\Resources\AssetAcquisitions\AssetAcquisitionResource;
use App\Filament\App\Resources\Assets\AssetResource;
use App\Filament\App\Resources\InventoryItems\InventoryItemResource;
use App\Models\Account;
use App\Models\Asset;
use App\Models\BankStatement;
use App\Models\InventoryItem;
use App\Models\Module;
use App\Models\User;
use App\Modules\Events\ModuleDisabled;
use App\Modules\Events\ModuleEnabled;
use App\Modules\FixedAssets\FixedAssetsModule;
use App\Modules\Inventory\InventoryModule;
use App\Modules\ModuleManager;
use App\Modules\Reconciliation\ReconciliationModule;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Event;

it('can turn financial features off and back on without changing their recorded balances or data', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $item = InventoryItem::factory()->create(['team_id' => $team->id, 'current_quantity' => 7, 'average_cost' => '15.00']);
    $account = Account::factory()->create(['team_id' => $team->id]);
    $statement = BankStatement::factory()->create(['account_id' => $account->getKey(), 'team_id' => $team->id, 'ending_balance' => '240.00']);
    $asset = new Asset([
        'asset_name' => 'Synthetic stockroom equipment',
        'asset_cost' => '360.00',
        'useful_life_years' => 3,
        'depreciation_method' => 'straight_line',
        'salvage_value' => '0.00',
        'acquisition_date' => '2026-12-01',
        'is_active' => true,
    ]);
    $asset->forceFill(['team_id' => $team->id])->save();
    $records = [$item, $statement, $asset];
    $snapshots = array_map(fn ($model): array => $model->fresh()->getRawOriginal(), $records);
    $manager = new ModuleManager();
    foreach ([InventoryModule::class, ReconciliationModule::class, FixedAssetsModule::class] as $class) {
        $manager->register(new $class());
        Module::updateOrCreate(['name' => $class::KEY], ['enabled' => true]);
        expect($manager->disable($class::KEY))->toBeTrue()
            ->and($class::isActive())->toBeFalse()
            ->and((bool) Module::where('name', $class::KEY)->value('enabled'))->toBeFalse();
    }
    expect(InventoryItemResource::canAccess())->toBeFalse()
        ->and(AssetResource::canAccess())->toBeFalse()
        ->and(AssetAcquisitionResource::canAccess())->toBeFalse();

    foreach ([InventoryModule::class, ReconciliationModule::class, FixedAssetsModule::class] as $class) {
        expect($manager->enable($class::KEY))->toBeTrue()
            ->and($class::isActive())->toBeTrue()
            ->and((bool) Module::where('name', $class::KEY)->value('enabled'))->toBeTrue();
    }
    expect(InventoryItemResource::canAccess())->toBeTrue()
        ->and(AssetResource::canAccess())->toBeTrue()
        ->and(AssetAcquisitionResource::canAccess())->toBeTrue()
        ->and(array_map(fn ($model): array => $model->fresh()->getRawOriginal(), $records))->toBe($snapshots);
});

it('keeps a completed inventory feature transition consistent when a noncritical listener fails', function (): void {
    $manager = new ModuleManager();
    $manager->register(new InventoryModule());
    Module::updateOrCreate(['name' => InventoryModule::KEY], ['enabled' => true]);
    $events = [];
    Event::listen(ModuleDisabled::class, function (ModuleDisabled $event) use (&$events): void {
        if ($event->name === InventoryModule::KEY) {
            $events[] = 'disabled';
            throw new RuntimeException('Synthetic notification failure');
        }
    });
    Event::listen(ModuleEnabled::class, function (ModuleEnabled $event) use (&$events): void {
        if ($event->name === InventoryModule::KEY) {
            $events[] = 'enabled';
            throw new RuntimeException('Synthetic notification failure');
        }
    });

    expect($manager->disable(InventoryModule::KEY))->toBeTrue()
        ->and(InventoryModule::isActive())->toBeFalse()
        ->and($manager->enable(InventoryModule::KEY))->toBeTrue()
        ->and(InventoryModule::isActive())->toBeTrue()
        ->and($events)->toBe(['disabled', 'enabled']);
});

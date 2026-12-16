<?php

declare(strict_types=1);

use App\Models\Module;
use App\Modules\FixedAssets\FixedAssetsModule;
use App\Modules\Inventory\InventoryModule;
use App\Modules\Reconciliation\ReconciliationModule;
use App\Modules\Support\InstalledModuleAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\LegacyModules\VerifiedFixture\VerifiedFixtureModule;

it('keeps core feature defaults available while the optional module registry migration is pending', function (): void {
    // Model an upgrade inspection using a separate empty database. The normal
    // migrated application database and its module choices must stay untouched.
    Module::create(['name' => FixedAssetsModule::KEY, 'enabled' => false]);
    $default = DB::getDefaultConnection();
    config(['database.connections.empty_module_upgrade' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]]);
    DB::setDefaultConnection('empty_module_upgrade');
    try {
        expect(Schema::hasTable('modules'))->toBeFalse()
            ->and(FixedAssetsModule::isActive())->toBeTrue()
            ->and(InventoryModule::isActive())->toBeTrue()
            ->and(ReconciliationModule::isActive())->toBeTrue()
            ->and(Schema::hasTable('modules'))->toBeFalse();
        $installed = new InstalledModuleAdapter(VerifiedFixtureModule::class);
        expect($installed->getName())->toBe('VerifiedFixture')->and($installed->isEnabled())->toBeFalse();
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('empty_module_upgrade');
    }
    expect(FixedAssetsModule::isActive())->toBeFalse()
        ->and(Module::query()->sole()->name)->toBe(FixedAssetsModule::KEY);
});

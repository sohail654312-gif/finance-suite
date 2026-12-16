<?php

declare(strict_types=1);

use App\Models\Module;
use App\Modules\ModuleManager;
use App\Modules\Support\InstalledModuleAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    config([
        'modules.path' => base_path('tests/Fixtures/LegacyModules/absent'),
        'modules.cache' => true,
        'modules.cache_key' => 'finance.sprint.module.fixture',
        'modular.modules_directory' => 'tests/Fixtures/LegacyModules',
        'modular.modules_namespace' => 'Tests\\Fixtures\\LegacyModules',
        'cache.default' => 'fixture_serialized',
        'cache.stores.fixture_serialized' => ['driver' => 'array', 'serialize' => true],
        'verifiedfixture' => ['format' => 'synthetic'],
        'metadatadefaultsmodule' => 'not-config-array',
    ]);
});

it('retains trusted installed module metadata across a serializing application cache', function (): void {
    Log::spy();
    $registry = new ModuleManager();
    expect($registry->get('VerifiedFixture'))->toBeInstanceOf(InstalledModuleAdapter::class)
        ->and($registry->getModuleInfo('VerifiedFixture'))->toMatchArray([
            'name' => 'VerifiedFixture', 'version' => '2.8.0', 'description' => 'Synthetic installed module',
            'enabled' => false, 'config' => ['format' => 'synthetic'],
        ])
        ->and($registry->getModuleInfo('MetadataDefaultsModule'))->toMatchArray([
            'name' => 'MetadataDefaultsModule', 'version' => '1.0.0', 'description' => '',
            'enabled' => false, 'config' => [], 'dependencies' => [],
        ])
        ->and($registry->has('UnavailableFixture'))->toBeFalse()
        ->and($registry->has('MissingEntrypoint'))->toBeFalse()
        ->and(Module::where('name', 'MissingEntrypoint')->exists())->toBeFalse()
        ->and(Cache::has('finance.sprint.module.fixture'))->toBeTrue()
        ->and((new ModuleManager())->getAllModulesInfo())->toBe($registry->getAllModulesInfo());
    Log::shouldHaveReceived('warning')->with('Configured module could not be loaded.', [
        'module' => 'UnavailableFixture', 'exception_type' => RuntimeException::class,
    ])->once();
});

it('updates installed module state in the registry and in persisted records', function (): void {
    $registry = new ModuleManager();
    $key = 'VerifiedFixture';
    expect($registry->enable($key))->toBeTrue()
        ->and($registry->get($key)->isEnabled())->toBeTrue()
        ->and((new ModuleManager())->get($key)->isEnabled())->toBeTrue();
    expect($registry->disable($key))->toBeTrue()->and($registry->get($key)->isEnabled())->toBeFalse();
    expect($registry->install($key))->toBeTrue()->and($registry->get($key)->isEnabled())->toBeTrue();
    expect($registry->uninstall($key))->toBeTrue()->and($registry->get($key)->isEnabled())->toBeFalse();
    expect((bool) Module::where('name', $key)->value('enabled'))->toBeFalse()
        ->and((new ModuleManager())->get($key)->isEnabled())->toBeFalse();
});

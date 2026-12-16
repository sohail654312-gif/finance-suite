<?php

declare(strict_types=1);

namespace Liberu\Accounting\SageAccountingMigrationLivewire;

use Illuminate\Support\ServiceProvider;

final class SageAccountingMigrationLivewireServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $views = __DIR__.'/../resources/views';
        if (is_dir($views)) {
            $this->loadViewsFrom($views, 'module-accounting-sage-accounting-migration');
        }
    }
}

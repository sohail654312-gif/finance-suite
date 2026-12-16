<?php

declare(strict_types=1);

namespace Liberu\Accounting\RegionalPacksLivewire;

use Illuminate\Support\ServiceProvider;

final class RegionalPacksLivewireServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $views = __DIR__.'/../resources/views';
        if (is_dir($views)) {
            $this->loadViewsFrom($views, 'module-accounting-regional-packs');
        }
    }
}

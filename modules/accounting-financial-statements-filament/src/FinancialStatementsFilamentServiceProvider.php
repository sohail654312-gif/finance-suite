<?php

declare(strict_types=1);

namespace Liberu\Accounting\FinancialStatementsFilament;

use Illuminate\Support\ServiceProvider;

final class FinancialStatementsFilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'accounting-financial-statements-filament');
    }
}

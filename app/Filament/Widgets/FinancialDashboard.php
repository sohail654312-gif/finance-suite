<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\GeneralLedgerService;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FinancialDashboard extends BaseWidget
{
    protected ?string $pollingInterval = '15s';

    protected static bool $isLazy = false;

    #[\Override]
    protected function getStats(): array
    {
        // The panel restores its own authorized tenant on page loads and Livewire
        // refreshes. A different team saved on the user is not this dashboard.
        $teamId = Filament::getTenant()?->getKey();
        $metrics = $teamId === null ? null : app(GeneralLedgerService::class)->getWorkspaceKeyMetrics((int) $teamId);

        if ($metrics === null) {
            return [Stat::make('Workspace totals unavailable', '—')
                ->description('Select a workspace to see its totals')];
        }

        return [
            Stat::make('Total Revenue', '$'.number_format((float) $metrics['revenue'], 2))
                ->description('Total revenue this month')
                ->chart($metrics['revenueChart'])
                ->color('success'),

            Stat::make('Total Expenses', '$'.number_format((float) $metrics['expenses'], 2))
                ->description('Total expenses this month')
                ->chart($metrics['expensesChart'])
                ->color('danger'),

            Stat::make('Net Income', '$'.number_format($metrics['netIncome'], 2))
                ->description('Net income this month')
                ->chart($metrics['netIncomeChart'])
                ->color($metrics['netIncome'] >= 0 ? 'success' : 'danger'),
        ];
    }
}

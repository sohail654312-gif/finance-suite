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

        if ($metrics['state'] === 'mixed' || $metrics['state'] === 'unknown') {
            return [Stat::make('Workspace totals unavailable', '—')
                ->description($metrics['state'] === 'mixed'
                    ? 'Posted activity uses multiple currencies'
                    : 'Posted activity has an unrecorded currency')];
        }

        if ($metrics['state'] === 'empty') {
            return [Stat::make('Total Revenue', '0.00'), Stat::make('Total Expenses', '0.00'), Stat::make('Net Income', '0.00')];
        }

        $amount = static function (int $cents) use ($metrics): string {
            $fraction = str_pad((string) abs($cents % 100), 2, '0', STR_PAD_LEFT);

            return $metrics['currency'].' '.($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.$fraction;
        };

        return [
            Stat::make('Total Revenue', $amount($metrics['revenue']))
                ->description('Total revenue this month')
                ->chart($metrics['revenueChart'])
                ->color('success'),

            Stat::make('Total Expenses', $amount($metrics['expenses']))
                ->description('Total expenses this month')
                ->chart($metrics['expensesChart'])
                ->color('danger'),

            Stat::make('Net Income', $amount($metrics['netIncome']))
                ->description('Net income this month')
                ->chart($metrics['netIncomeChart'])
                ->color($metrics['netIncome'] >= 0 ? 'success' : 'danger'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Customer\Widgets;

use App\Models\Invoice;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class PortalBalanceWidget extends BaseWidget
{
    /**
     * @return array<int, Stat>
     */
    #[\Override]
    protected function getStats(): array
    {
        $customerId = Auth::guard('customer')->id();

        $openTotal = (float) Invoice::query()
            ->where('customer_id', $customerId)
            ->where('payment_status', '!=', 'paid')
            ->sum('total_amount');

        $count = Invoice::query()->where('customer_id', $customerId)->count();

        return [
            Stat::make('Open invoice total', number_format($openTotal, 2)),
            Stat::make('Invoices', (string) $count),
        ];
    }
}

<x-filament-panels::page>
    {{ $this->content }}

    @if ($profitAndLoss)
        <x-filament::section heading="Profit & Loss (consolidated)">
            <div class="grid grid-cols-2 gap-2">
                <span>Revenue</span><span>{{ number_format($profitAndLoss['consolidated']['revenue'], 2) }}</span>
                <span>Expenses</span><span>{{ number_format($profitAndLoss['consolidated']['expenses'], 2) }}</span>
                <span>Intercompany eliminated (revenue)</span><span>{{ number_format($profitAndLoss['eliminations']['revenue'], 2) }}</span>
                <span class="font-bold">Net income</span><span class="font-bold">{{ number_format($profitAndLoss['consolidated']['net_income'], 2) }}</span>
            </div>
        </x-filament::section>
    @endif

    @if ($balanceSheet)
        <x-filament::section heading="Balance Sheet (consolidated)">
            <div class="grid grid-cols-2 gap-2">
                <span>Assets</span><span>{{ number_format($balanceSheet['consolidated']['assets'], 2) }}</span>
                <span>Liabilities</span><span>{{ number_format($balanceSheet['consolidated']['liabilities'], 2) }}</span>
                <span>Equity</span><span>{{ number_format($balanceSheet['consolidated']['equity'], 2) }}</span>
            </div>
        </x-filament::section>
    @endif

    @if ($cashFlow)
        @php
            $cashAmount = static fn (string $amount): string => preg_replace('/(?<=\d)(?=(?:\d{3})+\.)/', ',', $amount) ?? $amount;
        @endphp
        <x-filament::section heading="Cash Flow (direct method)">
            <p class="mb-4 text-sm">
                {{ $cashFlow['currency'] === null ? 'Reporting currency unknown' : 'Reporting currency '.$cashFlow['currency'] }}
            </p>
            @if (! $cashFlow['classification_complete'])
                <p role="alert" class="mb-4 text-sm text-amber-700 dark:text-amber-400">
                    Review cash account setup, unclassified journals and intercompany cash before sign-off.
                </p>
            @endif
            <div class="grid grid-cols-2 gap-2">
                <span>Beginning cash</span><span>{{ $cashAmount($cashFlow['consolidated']['beginning_cash']) }}</span>
                <span>Operating cash flow</span><span>{{ $cashAmount($cashFlow['consolidated']['operating']) }}</span>
                <span>Investing cash flow</span><span>{{ $cashAmount($cashFlow['consolidated']['investing']) }}</span>
                <span>Financing cash flow</span><span>{{ $cashAmount($cashFlow['consolidated']['financing']) }}</span>
                <span>Unclassified cash flow</span><span>{{ $cashAmount($cashFlow['consolidated']['unclassified_net_change_in_cash']) }}</span>
                <span>Net change in cash</span><span>{{ $cashAmount($cashFlow['consolidated']['net_change_in_cash']) }}</span>
                <span>Ending cash</span><span>{{ $cashAmount($cashFlow['consolidated']['ending_cash']) }}</span>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section heading="Profit and loss">
        <p class="mb-4 text-sm">{{ $statement['period']['start_date'] }} to {{ $statement['period']['end_date'] }}</p>
        <dl class="grid grid-cols-2 gap-2">
            <dt>Revenue</dt>
            <dd>{{ number_format($statement['revenue']['total'], 2) }}</dd>
            <dt>Cost of goods sold</dt>
            <dd>{{ number_format($statement['cost_of_goods_sold']['total'], 2) }}</dd>
            <dt>Expenses</dt>
            <dd>{{ number_format($statement['expenses']['total'], 2) }}</dd>
            <dt class="font-semibold">Net income</dt>
            <dd class="font-semibold">{{ number_format($statement['net_income'], 2) }}</dd>
        </dl>
    </x-filament::section>
</x-filament-panels::page>

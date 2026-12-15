<x-filament-panels::page>
    <x-filament::section>
        <h2 class="text-xl font-bold mb-4">Depreciation Schedule for {{ $assetName }}</h2>

        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left text-gray-500">
                <thead class="text-xs text-gray-700 uppercase bg-gray-50">
                    <tr>
                        <th scope="col" class="px-6 py-3">Year</th>
                        <th scope="col" class="px-6 py-3">Calculation Date</th>
                        <th scope="col" class="px-6 py-3">Depreciation Expense</th>
                        <th scope="col" class="px-6 py-3">Accumulated Depreciation</th>
                        <th scope="col" class="px-6 py-3">Ending Book Value</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr class="bg-white border-b">
                            <td class="px-6 py-4">{{ $row->year }}</td>
                            <td class="px-6 py-4">{{ $row->calculation_date?->toDateString() }}</td>
                            <td class="px-6 py-4">{{ number_format($row->depreciation_amount, 2) }}</td>
                            <td class="px-6 py-4">{{ number_format($row->accumulated_depreciation, 2) }}</td>
                            <td class="px-6 py-4">{{ number_format($row->book_value, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-6 py-4">No depreciation calculations have been recorded for this asset.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
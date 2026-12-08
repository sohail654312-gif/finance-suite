<x-filament-widgets::widget>
    <x-filament::section heading="Social links">
        @forelse ($links as $name => $url)
            <x-filament::link :href="$url" target="_blank" rel="noopener noreferrer" class="me-4">
                {{ $name }}
            </x-filament::link>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">No social links configured.</p>
        @endforelse
    </x-filament::section>
</x-filament-widgets::widget>

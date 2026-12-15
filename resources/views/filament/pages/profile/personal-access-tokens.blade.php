<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Personal Access Tokens</x-slot>
        <p class="text-sm text-gray-500">Review or revoke existing API tokens for this account.</p>
        <ul class="mt-4 space-y-2">
            @forelse ($tokens as $token)
                <li class="flex justify-between gap-4" wire:key="api-token-{{ $token->getKey() }}">
                    <div>
                        <span>{{ $token->name }}</span>
                        <p class="text-sm text-gray-500">Last used: {{ $token->last_used_at?->toDateString() ?? 'Never recorded' }}</p>
                    </div>
                    <x-filament::button size="sm" color="danger"
                        wire:click="revokeApiToken({{ (int) $token->getKey() }})"
                        wire:confirm="Revoke this API token? Applications using it will lose access.">Revoke</x-filament::button>
                </li>
            @empty
                <li>No API tokens are recorded for this account.</li>
            @endforelse
        </ul>
    </x-filament::section>
</x-filament-panels::page>

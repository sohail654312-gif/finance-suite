<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <p class="mb-4 text-sm text-gray-600">
            {{ __('Please confirm access to your account by entering the authentication code provided by your authenticator application.') }}
        </p>

        <x-validation-errors class="mb-4" />

        <form method="POST" action="{{ route('two-factor.login') }}">
            @csrf

            <div class="mt-4">
                <x-label for="code" value="{{ __('Code') }}" />
                <x-input id="code" class="block mt-1 w-full" type="text" inputmode="numeric" name="code" autocomplete="one-time-code" autofocus required />
            </div>

            <div class="mt-4 flex justify-end">
                <x-button>{{ __('Log in') }}</x-button>
            </div>
        </form>

        <details class="mt-6 border-t border-gray-200 pt-4" @if ($errors->has('recovery_code')) open @endif>
            <summary class="cursor-pointer text-sm font-medium text-gray-700 underline">
                {{ __('Use a recovery code') }}
            </summary>

            <p class="mt-3 text-sm text-gray-600">
                {{ __('Please confirm access to your account by entering one of your emergency recovery codes.') }}
            </p>

            <form method="POST" action="{{ route('two-factor.login') }}">
                @csrf

                <div class="mt-4">
                    <x-label for="recovery_code" value="{{ __('Recovery Code') }}" />
                    <x-input id="recovery_code" class="block mt-1 w-full" type="text" name="recovery_code" autocomplete="off" required />
                </div>

                <div class="mt-4 flex justify-end">
                    <x-button>{{ __('Log in') }}</x-button>
                </div>
            </form>
        </details>
    </x-authentication-card>
</x-guest-layout>

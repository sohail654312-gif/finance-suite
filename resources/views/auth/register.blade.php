@extends('layouts.finance-auth')

@section('title', __('Sign up'))

@section('content')
    <h1>{{ __('Sign up') }}</h1>
    <p class="ce-subtle">{{ __('Create your account and set up a new workspace for your business.') }}</p>

    @if ($errors->any())
        <ul class="ce-auth-errors" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('register') }}" class="ce-auth-form">
        @csrf
        <div>
            <label for="name">{{ __('Full name') }}</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" required autocomplete="name">
        </div>
        <div>
            <label for="email">{{ __('Work email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">
        </div>
        <div>
            <label for="password">{{ __('Password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="new-password">
        </div>
        <div>
            <label for="password_confirmation">{{ __('Confirm password') }}</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
        </div>

        @if (\Laravel\Jetstream\Jetstream::hasTermsAndPrivacyPolicyFeature())
            <div class="ce-auth-options">
                <label for="terms"><input id="terms" type="checkbox" name="terms" value="1" required @checked(old('terms'))>{{ __('I agree to the terms of service and privacy policy') }}</label>
                @if (\Illuminate\Support\Facades\Route::has('terms.show') && \Illuminate\Support\Facades\Route::has('policy.show'))
                    <a href="{{ route('terms.show') }}">{{ __('Terms of service') }}</a>
                    <a href="{{ route('policy.show') }}">{{ __('Privacy policy') }}</a>
                @endif
            </div>
        @endif
        <button type="submit">{{ __('Create account') }}</button>
    </form>

    <div class="ce-auth-switch">
        <p>{{ __('Already have an account?') }}</p>
        <a href="{{ route('login') }}">{{ __('Sign in') }}</a>
    </div>
@endsection

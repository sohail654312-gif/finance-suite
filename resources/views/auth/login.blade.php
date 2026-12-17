@extends('layouts.finance-auth')

@section('title', __('Sign in'))

@section('content')
    <h1>{{ __('Sign in') }}</h1>
    <p class="ce-subtle">{{ __('Enter your work email to open your finance workspace.') }}</p>

    @if ($errors->any())
        <ul class="ce-auth-errors" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('login') }}" class="ce-auth-form">
        @csrf
        <div>
            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username">
        </div>
        <div>
            <label for="password">{{ __('Password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">
        </div>
        <div class="ce-auth-options">
            <label for="remember_me"><input id="remember_me" type="checkbox" name="remember">{{ __('Remember me') }}</label>
            <a href="{{ route('password.request') }}">{{ __('Forgot your password?') }}</a>
        </div>
        <button type="submit">{{ __('Sign in') }}</button>
    </form>

    @if (count(config('socialstream.providers', [])) > 0)
        <nav class="ce-auth-social" aria-label="{{ __('Other sign in options') }}">
            @foreach (config('socialstream.providers', []) as $provider)
                <a href="{{ route('oauth.redirect', ['provider' => $provider]) }}">{{ __('Continue with :provider', ['provider' => \Illuminate\Support\Str::headline($provider)]) }}</a>
            @endforeach
        </nav>
    @endif
    <a class="ce-auth-back" href="{{ route('home') }}">{{ __('Back to home') }}</a>
@endsection

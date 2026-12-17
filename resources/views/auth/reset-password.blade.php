@extends('layouts.finance-auth')

@section('title', __('Choose a new password'))

@section('content')
    <h1>{{ __('Choose a new password') }}</h1>
    <p class="ce-subtle">{{ __('Set a new password for your finance workspace.') }}</p>

    @if ($errors->any())
        <ul class="ce-auth-errors" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('password.update') }}" class="ce-auth-form">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        <div>
            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email', $request->email) }}" required autocomplete="username">
        </div>
        <div>
            <label for="password">{{ __('New password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="new-password">
        </div>
        <div>
            <label for="password_confirmation">{{ __('Confirm password') }}</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
        </div>
        <button type="submit">{{ __('Reset password') }}</button>
    </form>
    <a class="ce-auth-back" href="{{ route('login') }}">{{ __('Back to sign in') }}</a>
@endsection

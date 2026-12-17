@extends('layouts.finance-auth')

@section('title', __('Reset password'))

@section('content')
    <h1>{{ __('Reset password') }}</h1>
    <p class="ce-subtle">{{ __('Enter your work email to request a password reset link.') }}</p>

    @session('status')
        <p class="ce-auth-success" role="status">{{ $value }}</p>
    @endsession
    @if ($errors->any())
        <ul class="ce-auth-errors" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('password.email') }}" class="ce-auth-form">
        @csrf
        <div>
            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username">
        </div>
        <button type="submit">{{ __('Email password reset link') }}</button>
    </form>
    <a class="ce-auth-back" href="{{ route('login') }}">{{ __('Back to sign in') }}</a>
@endsection

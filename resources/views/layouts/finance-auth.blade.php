<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') | Codeedge Finance Suite</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('brand/codeedge-icon.svg') }}">
    <link rel="stylesheet" href="{{ asset('brand/finance-suite.css') }}">
</head>
<body class="ce-auth">
    <main class="ce-auth-shell">
        <aside class="ce-auth-brand" aria-label="Codeedge Finance Suite">
            <img src="{{ asset('brand/codeedge.svg') }}" width="192" height="48" alt="Codeedge">
            <p class="ce-eyebrow">ACCOUNTING WORKSPACE</p>
            <p class="ce-auth-product">Finance <br>Suite</p>
            <p class="ce-auth-summary">{{ __('Manage invoices, supplier bills and your ledger in one workspace.') }}</p>
            @if (config('finance-suite.demo'))
                <span class="ce-demo">{{ __('Demo workspace · Sample data only') }}</span>
            @endif
        </aside>
        <section class="ce-auth-content">
            @yield('content')
        </section>
    </main>
</body>
</html>

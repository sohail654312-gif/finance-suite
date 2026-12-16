<?php

declare(strict_types=1);

use App\Http\Middleware\TrustIngressScheme;
use Illuminate\Http\Request;

afterEach(function (): void {
    Request::setTrustedProxies([], 0);
});

it('keeps the secure guest redirect when the request comes through the selected TLS proxy', function (): void {
    config(['app.trusted_https_proxies' => '127.0.0.1, 10.10.0.0/24, ::1/128']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.7', 'HTTP_HOST' => 'accounting.example.test'])
        ->get('http://accounting.example.test/app/bills', ['X-Forwarded-Proto' => 'https'])
        ->assertRedirect('https://accounting.example.test/login');
});

it('uses only the scheme from a named proxy and ignores forwarded host and client identity', function (): void {
    config(['app.trusted_https_proxies' => '127.0.0.1, ::1']);
    $modeled = Request::create('http://accounting.example.test:8447/path', 'GET', server: [
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'irrelevant.example.test',
        'HTTP_X_FORWARDED_PORT' => '4448',
        'HTTP_X_FORWARDED_FOR' => '192.0.2.3',
    ]);

    $parsed = app(TrustIngressScheme::class)->handle($modeled, function (Request $r) {
        return response()->json([$r->isSecure(), $r->getHost(), $r->getPort(), $r->ip()]);
    });
    expect($parsed->getData())->toBe([true, 'accounting.example.test', 8447, '127.0.0.1']);
});

it('does not trust wildcard, arbitrary, invalid or unrelated forwarded declarations', function (): void {
    foreach ([null, '', '*', '**', 'REMOTE_ADDR', '0.0.0.0/0, ::/0', 'bad-host, 127.0.0.1/abc, ::1/129, 10.0.0.0/33', '::1, 192.0.2.10'] as $configured) {
        config(['app.trusted_https_proxies' => $configured]);
        $r = Request::create('http://accounting.example.test/profile', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        $checked = app(TrustIngressScheme::class)->handle($r, fn (Request $request) => response($request->isSecure() ? 'yes' : 'no'));
        expect($checked->getContent())->toBe('no');
    }
});

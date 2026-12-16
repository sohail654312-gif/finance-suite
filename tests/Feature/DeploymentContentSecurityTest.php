<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;

function nonceFromFinanceCsp(string $header): string
{
    preg_match("/script-src 'self' 'nonce-([a-zA-Z0-9]+)'/", $header, $match);

    return $match[1] ?? '';
}

it('issues a fresh deployment nonce before rendering and restores the previous scope afterwards', function (): void {
    $original = app()->environment();
    $previous = Vite::cspNonce();
    app()->instance('env', 'staging');
    Vite::useCspNonce('old-fixture-nonce');

    try {
        $route = fn () => response('<script nonce="'.Vite::cspNonce().'"></script>');
        $first = app(SecurityHeaders::class)->handle(Request::create('/'), $route);
        $second = app(SecurityHeaders::class)->handle(Request::create('/'), $route);
        $policy = (string) $first->headers->get('Content-Security-Policy');
        $one = nonceFromFinanceCsp($policy);
        $two = nonceFromFinanceCsp((string) $second->headers->get('Content-Security-Policy'));

        expect($one)->not->toBeEmpty()->not->toBe($two);
        expect($first->getContent())->toContain('nonce="'.$one.'"')
            ->and($second->getContent())->toContain('nonce="'.$two.'"')
            ->and($policy)->toContain("form-action 'self'")->not->toContain("'unsafe-eval'")
            ->and(explode(';', $policy)[1])->not->toContain("'unsafe-inline'")
            ->and(Vite::cspNonce())->toBe('old-fixture-nonce');
    } finally {
        Vite::useCspNonce($previous ?? '');
        app()->instance('env', $original);
    }
});

it('restores the deployment nonce even if the downstream renderer throws', function (): void {
    $original = app()->environment();
    $previous = Vite::cspNonce();
    app()->instance('env', 'production');
    Vite::useCspNonce('test-outer-nonce');
    try {
        expect(fn () => app(SecurityHeaders::class)->handle(Request::create('/synthetic'), function (): never {
            throw new RuntimeException('synthetic renderer failure');
        }))->toThrow(RuntimeException::class, 'synthetic renderer failure');
        expect(Vite::cspNonce())->toBe('test-outer-nonce');
    } finally {
        Vite::useCspNonce($previous ?? '');
        app()->instance('env', $original);
    }
});

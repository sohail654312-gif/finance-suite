<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TrustIngressScheme
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = config('app.trusted_https_proxies');
        $validated = [];

        if (is_string($configured)) {
            foreach (explode(',', $configured) as $proxy) {
                $proxy = trim($proxy);
                [$address, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);
                if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                    continue;
                }

                $maximumPrefix = str_contains($address, ':') ? 128 : 32;
                if ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix < 1 || (int) $prefix > $maximumPrefix)) {
                    continue;
                }

                $validated[] = $proxy;
            }
        }

        // The edge supplies the real Host and must overwrite X-Forwarded-Proto.
        // Never accept a forwarded Host, client IP, port or arbitrary proxy.
        $request::setTrustedProxies($validated, Request::HEADER_X_FORWARDED_PROTO);

        return $next($request);
    }
}

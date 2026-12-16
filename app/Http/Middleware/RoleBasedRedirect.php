<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RoleBasedRedirect
{
    protected $roleRedirects = [
        'admin' => '/admin',
        'staff' => '/staff',
        'buyer' => '/buyer',
        'seller' => '/seller',
        'tenant' => '/tenant',
        'landlord' => '/landlord',
        'contractor' => '/contractor',
    ];

    public function handle(Request $request, Closure $next)
    {
        if ($this->isInTenantContext($request)) {
            return $next($request);
        }

        $user = Auth::user();
        if ($user === null) {
            return $next($request);
        }

        foreach ($this->roleRedirects as $role => $redirect) {
            if ($user->hasRole($role)) {
                return $this->shouldRedirect($request, $redirect) ? redirect($redirect) : $next($request);
            }
        }

        // Older deployments may still define a custom role landing.
        $role = $user->getRoleNames()->first();
        if ($role !== null) {
            $redirect = '/'.$role;

            return $this->shouldRedirect($request, $redirect) ? redirect($redirect) : $next($request);
        }

        return $next($request);
    }

    protected function isInTenantContext(Request $request): bool
    {
        // Check if the current route is already prefixed with a tenant identifier
        // This might need to be adjusted based on your exact tenancy implementation
        return $request->segment(1) === 'tenant' || $request->is('tenant/*');
    }

    protected function shouldRedirect(Request $request, string $redirect): bool
    {
        // Check if the current request path matches the redirect path
        $path = ltrim($redirect, '/');

        return ! $request->is($path, $path.'/*');
    }
}

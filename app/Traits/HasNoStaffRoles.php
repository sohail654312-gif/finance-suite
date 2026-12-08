<?php

declare(strict_types=1);

namespace App\Traits;

trait HasNoStaffRoles
{
    /** Portal identities always abstain from Shield's staff-role grant. */
    public function hasRole(mixed $roles, ?string $guard = null): bool
    {
        return false;
    }
}

<?php

declare(strict_types=1);

namespace Liberu\Accounting\PeriodsApi\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Liberu\Accounting\Core\Support\TenantOwnership;
use Liberu\Accounting\Periods\Models\AccountingPeriod;

final class AccountingPeriodsPolicy
{
    public function viewAny(?Authenticatable $user): bool
    {
        return $this->can($user, 'accounting.periods.read') && TenantOwnership::currentTeamId($user) !== null;
    }

    public function view(?Authenticatable $user, AccountingPeriod $period): bool
    {
        return $this->can($user, 'accounting.periods.read') && TenantOwnership::owns($user, $period->book?->team_id);
    }

    public function create(?Authenticatable $user): bool
    {
        return $this->can($user, 'accounting.periods.write') && TenantOwnership::currentTeamId($user, write: true) !== null;
    }

    public function update(?Authenticatable $user, AccountingPeriod $period): bool
    {
        return $this->can($user, 'accounting.periods.write') && TenantOwnership::owns($user, $period->book?->team_id, write: true);
    }

    private function can(?Authenticatable $user, string $ability): bool
    {
        return $user !== null && method_exists($user, 'tokenCan') && $user->tokenCan($ability);
    }
}

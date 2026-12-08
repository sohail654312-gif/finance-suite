<?php

declare(strict_types=1);

namespace Liberu\Accounting\PeriodsApi\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Liberu\Accounting\Periods\Models\AccountingPeriod;
use Liberu\Accounting\Periods\Support\PeriodBookAccess;

final class AccountingPeriodsPolicy
{
    public function viewAny(?Authenticatable $user): bool
    {
        return $this->can($user, 'accounting.periods.read') && PeriodBookAccess::currentTeamId($user) !== null;
    }

    public function view(?Authenticatable $user, AccountingPeriod $period): bool
    {
        return $this->can($user, 'accounting.periods.read') && PeriodBookAccess::allows($user, $period->book_id);
    }

    public function create(?Authenticatable $user): bool
    {
        return $this->can($user, 'accounting.periods.write') && PeriodBookAccess::currentTeamId($user, write: true) !== null;
    }

    public function update(?Authenticatable $user, AccountingPeriod $period): bool
    {
        return $this->can($user, 'accounting.periods.write') && PeriodBookAccess::allows($user, $period->book_id, write: true);
    }

    private function can(?Authenticatable $user, string $ability): bool
    {
        return $user !== null && method_exists($user, 'tokenCan') && $user->tokenCan($ability);
    }
}

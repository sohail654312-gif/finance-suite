<?php

declare(strict_types=1);

namespace Liberu\Accounting\Periods\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Support\TenantOwnership;

final class PeriodBookAccess
{
    public static function currentTeamId(?Authenticatable $user, bool $write = false): ?int
    {
        return TenantOwnership::currentTeamId($user, $write);
    }

    public static function allows(?Authenticatable $user, int|string $bookId, bool $write = false): bool
    {
        $teamId = self::currentTeamId($user, $write);

        return $teamId !== null && Book::query()->whereKey($bookId)->where('team_id', $teamId)->exists();
    }
}

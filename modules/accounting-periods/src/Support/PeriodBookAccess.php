<?php

declare(strict_types=1);

namespace Liberu\Accounting\Periods\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Support\TenantOwnership;

final class PeriodBookAccess
{
    public static function currentTeamId(?Authenticatable $user, bool $write = false): ?int
    {
        return TenantOwnership::currentTeamId($user, $write);
    }

    /** Ownership is the persisted workspace owner, not an administrator role. */
    public static function isWorkspaceOwner(?Authenticatable $user, int|string $bookId): bool
    {
        if (! $user instanceof Model || ! self::allows($user, $bookId, write: true)) {
            return false;
        }

        $actor = $user->newQuery()->whereKey($user->getAuthIdentifier())->first();
        $team = $actor?->getRelationValue('currentTeam');

        return $team instanceof Model
            && (string) $team->getAttribute('user_id') === (string) $actor->getKey()
            && Book::query()->whereKey($bookId)->where('team_id', $team->getKey())->exists();
    }

    public static function allows(?Authenticatable $user, int|string $bookId, bool $write = false): bool
    {
        $teamId = self::currentTeamId($user, $write);

        return $teamId !== null && Book::query()->whereKey($bookId)->where('team_id', $teamId)->exists();
    }
}

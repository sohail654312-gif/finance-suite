<?php

declare(strict_types=1);

namespace Liberu\Accounting\Core\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final class TenantOwnership
{
    public static function currentTeamId(?Authenticatable $user, bool $write = false): ?int
    {
        if (! $user instanceof Model || ! method_exists($user, 'belongsToTeam')) {
            return null;
        }

        $actor = $user->newQuery()->whereKey($user->getAuthIdentifier())->first();
        if (! $actor instanceof Model || ! method_exists($actor, 'belongsToTeam')) {
            return null;
        }
        $rawTeamId = $actor->getAttribute('current_team_id');
        if (! is_numeric($rawTeamId) || (int) $rawTeamId < 1) {
            return null;
        }

        $team = $actor->getRelationValue('currentTeam');
        if (! $team instanceof Model || (int) $team->getKey() !== (int) $rawTeamId || ! $actor->belongsToTeam($team)) {
            return null;
        }
        if ($write && (string) $team->getAttribute('user_id') !== (string) $actor->getKey()) {
            if (! method_exists($team, 'users') || ! $team->users()->whereKey($actor->getKey())->wherePivotIn('role', ['admin', 'accountant'])->exists()) {
                return null;
            }
        }

        return (int) $rawTeamId;
    }

    public static function owns(?Authenticatable $user, mixed $teamId, bool $write = false): bool
    {
        $currentTeamId = self::currentTeamId($user, $write);

        return $currentTeamId !== null
            && is_numeric($teamId)
            && $currentTeamId === (int) $teamId;
    }
}

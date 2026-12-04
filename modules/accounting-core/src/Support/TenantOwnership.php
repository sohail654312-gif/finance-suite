<?php

declare(strict_types=1);

namespace Liberu\Accounting\Core\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final class TenantOwnership
{
    public static function currentTeamId(?Authenticatable $user): ?int
    {
        if (! $user instanceof Model || ! method_exists($user, 'belongsToTeam')) {
            return null;
        }

        $rawTeamId = $user->getAttribute('current_team_id');
        if ((! is_int($rawTeamId) && ! is_string($rawTeamId)) || ! preg_match('/^[1-9]\d*$/D', (string) $rawTeamId)
            || filter_var($rawTeamId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return null;
        }

        $persistedUser = $user->fresh();
        if (! $persistedUser instanceof Model || ! method_exists($persistedUser, 'belongsToTeam') || (string) $persistedUser->getAttribute('current_team_id') !== (string) $rawTeamId) {
            return null;
        }

        $team = $persistedUser->getRelationValue('currentTeam');
        if (! $team instanceof Model || (string) $team->getKey() !== (string) $rawTeamId || ! $persistedUser->belongsToTeam($team)) {
            return null;
        }

        return (int) $rawTeamId;
    }

    public static function owns(?Authenticatable $user, mixed $teamId): bool
    {
        $currentTeamId = self::currentTeamId($user);

        return $currentTeamId !== null
            && (is_int($teamId) || is_string($teamId))
            && preg_match('/^[1-9]\d*$/D', (string) $teamId) === 1
            && filter_var($teamId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            && $currentTeamId === (int) $teamId;
    }
}

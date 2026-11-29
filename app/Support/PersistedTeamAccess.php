<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class PersistedTeamAccess
{
    public static function selectedTeamId(bool $write = false): ?int
    {
        $identity = auth()->user();
        $actor = $identity instanceof User ? User::query()->whereKey($identity->getKey())->first() : null;
        if ($actor === null || (int) $actor->current_team_id < 1) {
            return null;
        }
        $team = Team::query()->whereKey($actor->current_team_id)->first();
        if ($team === null) {
            return null;
        }
        if ((int) $team->user_id === (int) $actor->getKey()) {
            return (int) $team->getKey();
        }
        $membership = DB::table('team_user')->where('team_id', $team->getKey())->where('user_id', $actor->getKey())->first();
        if ($membership === null || ($write && ! in_array($membership->role, ['admin', 'accountant'], true))) {
            return null;
        }

        return (int) $team->getKey();
    }

    public static function requireWritableTeamId(): int
    {
        $teamId = self::selectedTeamId(write: true);
        if ($teamId === null) {
            abort(403);
        }

        return $teamId;
    }

    public static function canWriteRecord(Model $record): bool
    {
        $teamId = self::selectedTeamId(write: true);

        return $teamId !== null && (string) $record->getAttribute('team_id') === (string) $teamId;
    }
}

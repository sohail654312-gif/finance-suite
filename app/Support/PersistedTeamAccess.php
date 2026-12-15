<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PersistedTeamAccess
{
    /** @return list<int> */
    public static function authorizedTeamIds(bool $write = false): array
    {
        $identity = auth()->user();
        $actor = $identity instanceof User ? User::query()->whereKey($identity->getKey())->first() : null;
        if ($actor === null) {
            return [];
        }
        $memberships = self::activeMemberships((int) $actor->getKey())->select('team_id');
        if ($write) {
            $memberships->whereIn('role', ['admin', 'accountant']);
        }

        return Team::query()->where('status', 'active')->where(fn ($query) => $query->where('user_id', $actor->getKey())->orWhereIn('id', $memberships))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public static function selectedTeamId(bool $write = false): ?int
    {
        $identity = auth()->user();
        $actor = $identity instanceof User ? User::query()->whereKey($identity->getKey())->first() : null;
        if ($actor === null || (int) $actor->current_team_id < 1) {
            return null;
        }
        $team = Team::query()->whereKey($actor->current_team_id)->where('status', 'active')->first();
        if ($team === null) {
            return null;
        }
        if ((int) $team->user_id === (int) $actor->getKey()) {
            return (int) $team->getKey();
        }
        $membership = self::activeMemberships((int) $actor->getKey())->where('team_id', $team->getKey())->first();
        if ($membership === null || ($write && ! in_array($membership->role, ['admin', 'accountant'], true))) {
            return null;
        }

        return (int) $team->getKey();
    }

    public static function canReadTeam(int $teamId): bool
    {
        $identity = auth()->user();
        if (! $identity instanceof User || ! DB::table('users')->where('id', $identity->getKey())->exists()) {
            return false;
        }

        // Panel model scopes can hide the logged-in actor in an alternate
        // workspace. Resolve only their persisted identity and membership here.
        $memberships = self::activeMemberships((int) $identity->getKey())->select('team_id');

        return DB::table('teams')->where('id', $teamId)->where('status', 'active')
            ->where(fn (Builder $query): Builder => $query->where('user_id', $identity->getKey())->orWhereIn('id', $memberships))
            ->exists();
    }

    public static function activeMemberships(?int $actorId = null, ?ConnectionInterface $connection = null): Builder
    {
        $now = now();

        return ($connection ?? DB::connection())->table('team_user')->where('status', 'active')
            ->when($actorId !== null, fn (Builder $query): Builder => $query->where('user_id', $actorId))
            ->where(fn (Builder $query): Builder => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $now))
            ->where(fn (Builder $query): Builder => $query->whereNull('effective_until')->orWhere('effective_until', '>', $now));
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

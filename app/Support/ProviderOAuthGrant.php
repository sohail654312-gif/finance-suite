<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class ProviderOAuthGrant
{
    public static function issue(Request $request, string $provider): string
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        $state = Str::random(40);

        Cache::put(self::key($request, $provider), [
            'state' => $state,
            'team_id' => $teamId,
        ], now()->addMinutes(10));

        return $state;
    }

    public static function consume(Request $request, string $provider, string $state, int $invalidStatus = 403): int
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        $grant = Cache::pull(self::key($request, $provider));

        abort_unless(is_array($grant) && ($grant['team_id'] ?? null) === $teamId
            && is_string($grant['state'] ?? null) && hash_equals($grant['state'], $state), $invalidStatus, 'Invalid OAuth state');

        return $teamId;
    }

    private static function key(Request $request, string $provider): string
    {
        return $provider.'_oauth_state:'.$request->user()->id;
    }
}

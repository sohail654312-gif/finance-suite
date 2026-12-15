<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\TaxRate;

/** Read-only form preview for known, simple rates; never decides a posted amount. */
final class NativeDraftTaxPreview
{
    public static function amount(mixed $rateId, mixed $subtotal): ?string
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        if ($teamId === null || (! is_int($rateId) && ! is_string($rateId))
            || preg_match('/^[1-9]\d{0,17}$/D', (string) $rateId) !== 1) {
            return null;
        }
        if ((! is_int($subtotal) && ! is_float($subtotal) && ! is_string($subtotal))
            || preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', (string) $subtotal) !== 1) {
            return null;
        }

        $rate = TaxRate::query()->where('team_id', $teamId)->where('is_active', true)->where('is_compound', false)->find($rateId);
        $percent = $rate?->getRawOriginal('rate');
        if (! is_numeric($percent) || preg_match('/^\d{1,4}(?:\.\d{1,4})?$/D', (string) $percent) !== 1) {
            return null;
        }

        return bcround(bcdiv(bcmul((string) $subtotal, (string) $percent, 6), '100', 8), 2);
    }
}

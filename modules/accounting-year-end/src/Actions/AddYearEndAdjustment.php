<?php

declare(strict_types=1);

namespace Liberu\Accounting\YearEnd\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\YearEnd\Enums\YearEndAdjustmentStatus;
use Liberu\Accounting\YearEnd\Enums\YearEndStatus;
use Liberu\Accounting\YearEnd\Exceptions\InvalidYearEnd;
use Liberu\Accounting\YearEnd\Models\YearEndAdjustment;
use Liberu\Accounting\YearEnd\Models\YearEndPeriod;

final class AddYearEndAdjustment
{
    public function handle(YearEndPeriod $period, array $attributes): YearEndAdjustment
    {
        return DB::transaction(function () use ($period, $attributes): YearEndAdjustment {
            $period = YearEndPeriod::query()->lockForUpdate()->findOrFail($period->getKey());
            if (in_array($period->status, [YearEndStatus::Locked, YearEndStatus::Archived], true)) {
                throw new InvalidYearEnd('Locked or archived periods cannot receive adjustments.');
            }
            if ((float) ($attributes['amount'] ?? 0) === 0.0) {
                throw new InvalidYearEnd('A year-end adjustment requires a nonzero amount.');
            }
            foreach (['adjustment_ref', 'description'] as $field) {
                if (blank($attributes[$field] ?? null)) {
                    throw new InvalidYearEnd("{$field} is required.");
                }
            }

            $adjustment = $period->adjustments()->create([...$attributes, 'team_id' => $period->team_id, 'status' => YearEndAdjustmentStatus::Draft]);
            $period->update(['status' => YearEndStatus::Adjusted]);

            return $adjustment;
        });
    }
}

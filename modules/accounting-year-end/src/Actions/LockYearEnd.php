<?php

declare(strict_types=1);

namespace Liberu\Accounting\YearEnd\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\YearEnd\Enums\YearEndStatus;
use Liberu\Accounting\YearEnd\Exceptions\InvalidYearEnd;
use Liberu\Accounting\YearEnd\Models\YearEndPeriod;

final class LockYearEnd
{
    public function handle(YearEndPeriod $period, int $actor): YearEndPeriod
    {
        return DB::transaction(function () use ($period, $actor): YearEndPeriod {
            $period = YearEndPeriod::query()->lockForUpdate()->findOrFail($period->getKey());
            if (in_array($period->status, [YearEndStatus::Locked, YearEndStatus::Archived], true)) {
                throw new InvalidYearEnd('Year end is already closed.');
            }

            // This is the register adjustment subtotal, not a computed GL close.
            $retained = '0.00000000';
            foreach ($period->adjustments()->cursor() as $adjustment) {
                $retained = bcadd($retained, $adjustment->amount, 8);
            }

            $period->update(['status' => YearEndStatus::Locked, 'retained_earnings' => $retained, 'locked_by' => $actor, 'locked_at' => now()]);

            return $period->fresh('adjustments');
        });
    }
}

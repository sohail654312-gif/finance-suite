<?php

declare(strict_types=1);

namespace Liberu\Accounting\Consolidation\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\Consolidation\Enums\ConsolidationStatus;
use Liberu\Accounting\Consolidation\Exceptions\InvalidConsolidation;
use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;

final class PrepareConsolidatedReport
{
    public function handle(ConsolidationGroup $group, array $report): ConsolidationGroup
    {
        return DB::transaction(function () use ($group, $report): ConsolidationGroup {
            $group = ConsolidationGroup::query()->lockForUpdate()->findOrFail($group->getKey());
            if ($group->hasBookReport()) {
                throw new InvalidConsolidation('The prepared book report and its evidence are frozen.');
            }

            if (blank($group->entities) || blank($report['period'] ?? null)) {
                throw new InvalidConsolidation('At least one entity and a reporting period are required.');
            }

            $group->update(['status' => ConsolidationStatus::Ready, 'report' => $report]);

            return $group->refresh();
        });
    }
}

<?php

declare(strict_types=1);

namespace Liberu\Accounting\Consolidation\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\Consolidation\Exceptions\InvalidConsolidation;
use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;

final class RecordEliminations
{
    public function handle(ConsolidationGroup $group, array $elimination): ConsolidationGroup
    {
        return DB::transaction(function () use ($group, $elimination): ConsolidationGroup {
            $group = ConsolidationGroup::query()->lockForUpdate()->findOrFail($group->getKey());
            if ($group->hasBookReport()) {
                throw new InvalidConsolidation('The prepared book report and its evidence are frozen.');
            }

            if (blank($elimination['reference'] ?? null) || ! isset($elimination['amount'])) {
                throw new InvalidConsolidation('Elimination reference and amount are required.');
            }

            $group->update(['eliminations' => [...($group->eliminations ?? []), $elimination]]);

            return $group->refresh();
        });
    }
}

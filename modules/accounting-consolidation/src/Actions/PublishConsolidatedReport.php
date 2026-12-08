<?php

declare(strict_types=1);

namespace Liberu\Accounting\Consolidation\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\Consolidation\Enums\ConsolidationStatus;
use Liberu\Accounting\Consolidation\Exceptions\InvalidConsolidation;
use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;

final class PublishConsolidatedReport
{
    public function handle(ConsolidationGroup $group, array $translation = [], ?string $actor = null): ConsolidationGroup
    {
        return DB::transaction(function () use ($group, $translation, $actor): ConsolidationGroup {
            $group = ConsolidationGroup::query()->lockForUpdate()->findOrFail($group->getKey());
            $report = $group->report;
            if ($group->hasBookReport()) {
                if ($actor === null || $translation !== []) {
                    throw new InvalidConsolidation('Book reports require an authorized publisher and do not accept translation overrides.');
                }
                if ($group->status === ConsolidationStatus::Reported) {
                    return $group;
                }
                $report['publication'] = ['actor_id' => $actor, 'published_at' => now()->toIso8601String()];
            }

            if ($group->status !== ConsolidationStatus::Ready) {
                throw new InvalidConsolidation('Only ready consolidated reports can be published.');
            }

            $group->update(['status' => ConsolidationStatus::Reported, 'translation' => $translation, 'report' => $report]);

            return $group->refresh();
        });
    }
}

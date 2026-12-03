<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Team;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

class FinancialReportSnapshot
{
    /**
     * @template TResult
     *
     * @param  list<int>  $teamIds
     * @param  Closure(): TResult  $report
     * @return TResult
     */
    public function read(array $teamIds, Closure $report): mixed
    {
        $ids = array_values(array_unique(array_filter($teamIds, fn (int $id): bool => $id > 0)));
        sort($ids);

        return DB::transaction(function () use ($ids, $report) {
            $teams = Team::query()->whereKey($ids)->orderBy('id')->sharedLock()->toBase()->get(['id']);
            if ($teams->count() !== count($ids)) {
                throw new DomainException('A reporting team is no longer available.');
            }
            Account::query()->whereIn('team_id', $ids)->orderBy('id')->sharedLock()->toBase()->get(['id']);

            return $report();
        });
    }
}

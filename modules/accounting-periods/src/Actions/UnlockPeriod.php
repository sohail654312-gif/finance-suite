<?php

declare(strict_types=1);

namespace Liberu\Accounting\Periods\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Liberu\Accounting\Periods\Events\PeriodLockChanged;
use Liberu\Accounting\Periods\Exceptions\InvalidPeriodTransition;
use Liberu\Accounting\Periods\Models\AccountingPeriod;
use Liberu\Accounting\Periods\Support\PeriodBookAccess;

final class UnlockPeriod
{
    public function __construct(private readonly Dispatcher $events) {}

    public function handle(AccountingPeriod $period, ?Authenticatable $user, ?string $reason): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $user, $reason): AccountingPeriod {
            $period = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->getKey());
            abort_unless(PeriodBookAccess::isWorkspaceOwner($user, $period->book_id), 403);

            $reason = trim((string) $reason);
            if ($reason === '' || mb_strlen($reason) > 2000) {
                throw new InvalidPeriodTransition('Unlocking a period requires a written reason of up to 2000 characters.');
            }
            $actor = (string) $user->getAuthIdentifier();
            if ($period->locked_at === null) {
                return $period;
            }
            $evidence = $period->evidence ?? [];
            $evidence[] = ['action' => 'unlock', 'actor' => $actor, 'reason' => $reason, 'at' => now()->toIso8601String()];
            $period->forceFill(['locked_by' => null, 'locked_at' => null, 'evidence' => $evidence])->save();
            $period->refresh();
            DB::afterCommit(fn () => $this->events->dispatch(new PeriodLockChanged($period, false)));

            return $period;
        });
    }
}

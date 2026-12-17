<?php

declare(strict_types=1);

namespace Liberu\Accounting\Periods\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Liberu\Accounting\Periods\Enums\PeriodState;
use Liberu\Accounting\Periods\Events\PeriodStateChanged;
use Liberu\Accounting\Periods\Exceptions\InvalidPeriodTransition;
use Liberu\Accounting\Periods\Models\AccountingPeriod;
use Liberu\Accounting\Periods\Support\PeriodBookAccess;

final class TransitionPeriod
{
    public function __construct(private readonly Dispatcher $events) {}

    public function handle(AccountingPeriod $period, PeriodState $to, ?Authenticatable $user = null, ?string $reason = null): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $to, $user, $reason): AccountingPeriod {
            $period = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->getKey());
            abort_unless(PeriodBookAccess::allows($user, $period->book_id, write: true), 403);

            $actor = (string) $user->getAuthIdentifier();
            $from = $period->state;
            $allowed = ($from === PeriodState::Open && $to === PeriodState::SoftClosed) || ($from === PeriodState::SoftClosed && in_array($to, [PeriodState::Open, PeriodState::HardClosed], true));
            if (! $allowed) {
                throw new InvalidPeriodTransition("Cannot transition period from {$from->value} to {$to->value}.");
            }
            if ($to === PeriodState::Open) {
                abort_unless(PeriodBookAccess::isWorkspaceOwner($user, $period->book_id), 403);

                $reason = trim((string) $reason);
                if ($reason === '' || mb_strlen($reason) > 2000) {
                    throw new InvalidPeriodTransition('Reopening a period requires a written reason of up to 2000 characters.');
                }
                $period->reopened_by = $actor;
                $period->reopen_reason = $reason;
            }
            $period->state = $to;
            $evidence = $period->evidence ?? [];
            $evidence[] = [
                'action' => 'transition', 'from' => $from->value, 'to' => $to->value,
                'actor' => $actor, 'reason' => $reason, 'at' => now()->toIso8601String(),
            ];
            $period->evidence = $evidence;
            $period->save();
            DB::afterCommit(fn () => $this->events->dispatch(new PeriodStateChanged($period, $from, $to)));

            return $period->refresh();
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ApprovalCandidateSnapshot;
use Illuminate\Database\Eloquent\Model;

class ApprovalRule extends Model
{
    #[\Override]
    protected $fillable = ['team_id', 'approvable_type', 'min_amount', 'steps', 'deadline_days', 'fallback_role', 'is_active'];

    #[\Override]
    protected $casts = ['steps' => 'array', 'min_amount' => 'decimal:2', 'deadline_days' => 'integer', 'is_active' => 'boolean'];

    public static function matchFor(string $type, int|float|string $amount, int $teamId, bool $lock = false): ?self
    {
        $amount = ApprovalCandidateSnapshot::decimal($amount);

        return self::query()
            ->where('team_id', $teamId)
            ->where('approvable_type', $type)
            ->where('is_active', true)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->filter(fn (self $rule): bool => bccomp((string) $rule->min_amount, $amount, 2) <= 0)
            ->sort(fn (self $left, self $right): int => bccomp((string) $right->min_amount, (string) $left->min_amount, 2)
                ?: ((int) $right->getKey() <=> (int) $left->getKey()))
            ->first();
    }
}

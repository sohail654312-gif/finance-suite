<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ApprovalCandidateSnapshot;
use Illuminate\Database\Eloquent\Model;

class ApprovalRule extends Model
{
    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function (): ?bool {
            $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
            $this->newQuery()->whereKey($key)->lockForUpdate()->firstOrFail();
            if ($this->isDirty($this->getKeyName()) || ApprovalRequest::where('rule_id', $key)->exists()) {
                throw new \DomainException('Approval policies with review history must be deactivated instead of deleted.');
            }

            return parent::delete();
        });
    }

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

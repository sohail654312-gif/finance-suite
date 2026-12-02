<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\ApprovableRecord;
use App\Exceptions\ApprovalDeniedException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $status
 * @property int $team_id
 * @property int $current_step
 * @property-read ApprovableRecord|null $approvable
 * @property-read ApprovalRule|null $rule
 */
class ApprovalRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    #[\Override]
    protected $fillable = ['team_id', 'approvable_type', 'approvable_id', 'rule_id', 'status', 'current_step'];

    #[\Override]
    protected $casts = ['current_step' => 'integer', 'requested_by' => 'integer', 'approved_amount' => 'decimal:2', 'candidate_snapshot' => 'array'];

    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->protectEvidence(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->protectEvidence(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    private function protectEvidence(\Closure $save): bool
    {
        return $this->getConnection()->transaction(function () use ($save): bool {
            if ($this->exists) {
                $persisted = $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName()))->lockForUpdate()->firstOrFail();
                if ($persisted->candidate_fingerprint !== null) {
                    foreach ([$this->getKeyName(), 'team_id', 'approvable_type', 'approvable_id', 'rule_id', 'requested_by', 'approved_amount', 'currency', 'candidate_snapshot', 'candidate_fingerprint'] as $field) {
                        if ($this->getAttribute($field) !== $persisted->getAttribute($field)) {
                            throw new ApprovalDeniedException('Submitted approval evidence is immutable; submit a new request.');
                        }
                    }
                }
            }

            return $save();
        });
    }

    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<ApprovalStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalStep::class)->orderBy('position');
    }

    /**
     * @return BelongsTo<ApprovalRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(ApprovalRule::class, 'rule_id');
    }
}

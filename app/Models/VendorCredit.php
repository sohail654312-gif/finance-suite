<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\PersistedTeamAccess;
use App\Traits\IsTenantModel;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Vendor Credit Model
 *
 * Represents credits received from vendors for returns, overpayments, or adjustments.
 * Vendor credits can be applied to future bills from the vendor.
 *
 * @property int $vendor_credit_id
 * @property int|null $team_id
 * @property int $vendor_id
 * @property string $vendor_credit_number
 * @property string $credit_date
 * @property int|null $bill_id
 * @property float|string $subtotal_amount
 * @property float|string $tax_amount
 * @property float|string $total_amount
 * @property float|string $amount_applied
 * @property float|string $amount_remaining
 * @property-read TaxRate|null $taxRate
 * @property string $reason
 * @property string $status
 */
class VendorCredit extends Model
{
    use HasFactory, SoftDeletes;
    use IsTenantModel;

    #[\Override]
    protected $primaryKey = 'vendor_credit_id';

    #[\Override]
    protected $fillable = [
        'team_id',
        'vendor_id',
        'vendor_credit_number',
        'credit_date',
        'bill_id',
        'tax_rate_id',
        'subtotal_amount',
        'tax_amount',
        'total_amount',
        'amount_applied',
        'amount_remaining',
        'reason',
        'notes',
        'status',
    ];

    #[\Override]
    protected $casts = [
        'credit_date' => 'date',
        'subtotal_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_applied' => 'decimal:2',
        'amount_remaining' => 'decimal:2',
    ];

    #[\Override]
    protected $attributes = [
        'amount_applied' => 0,
        'status' => 'open',
    ];

    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($credit): void {
            if (empty($credit->vendor_credit_number)) {
                $credit->vendor_credit_number = self::generateCreditNumber();
            }
            if (empty($credit->status)) {
                $credit->status = 'open';
            }
        });

    }

    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $this->deriveApplicationBalances();

            return parent::save($options);
        });
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->getConnection()->transaction(function () use ($options, $uniqueBy): bool {
            $this->deriveApplicationBalances();

            return parent::saveOrIgnore($options, $uniqueBy);
        });
    }

    #[\Override]
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            $persisted = $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName(), $this->getKey()))->lockForUpdate()->firstOrFail();
            $persisted->authorizeAllocationActor();
            if ($persisted->applications()->exists()) {
                throw new DomainException('An allocated vendor credit cannot be deleted.');
            }

            return parent::delete();
        });
    }

    public static function canonicalAmount(mixed $amount, bool $positive = false): string
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || ! preg_match('/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/', (string) $amount)) {
            throw new DomainException('Credit amounts must be canonical decimal amounts with at most two decimal places.');
        }

        $canonical = bcadd((string) $amount, '0', 2);
        if ($positive && bccomp($canonical, '0', 2) <= 0) {
            throw new DomainException('Credit application amounts must be positive.');
        }

        return $canonical;
    }

    private function deriveApplicationBalances(): void
    {
        $persisted = $this->exists
            ? $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName(), $this->getKey()))->lockForUpdate()->firstOrFail()
            : null;
        // Validate raw input before cast-aware dirty checks can round it away.
        $total = self::canonicalAmount($this->getAttributes()['total_amount'] ?? '0.00');
        if ($persisted !== null) {
            $total = $this->isDirty('total_amount') ? $total : self::canonicalAmount($persisted->getRawOriginal('total_amount'));
            $this->vendor_id = $this->isDirty('vendor_id') ? $this->vendor_id : $persisted->vendor_id;
            $this->team_id = $this->isDirty('team_id') ? $this->team_id : $persisted->team_id;
            $this->status = $this->isDirty('status') ? $this->status : $persisted->status;
            if ((string) $persisted->team_id !== (string) $this->team_id) {
                throw new DomainException('An existing vendor credit cannot change team.');
            }
        }
        $applied = '0.00';
        if ($persisted !== null) {
            foreach ($persisted->applications()->cursor() as $application) {
                $applied = bcadd($applied, self::canonicalAmount($application->getRawOriginal('amount_applied'), positive: true), 2);
            }
            if (bccomp($applied, '0', 2) > 0
                && ((string) $persisted->vendor_id !== (string) $this->vendor_id
                    || (string) $persisted->team_id !== (string) $this->team_id)) {
                throw new DomainException('An allocated vendor credit cannot change vendor or team.');
            }
        }

        if (bccomp($total, $applied, 2) < 0) {
            throw new DomainException('The credit total cannot be less than its applications.');
        }
        $void = $persisted?->status === 'void' || $this->status === 'void';
        if ($void && bccomp($applied, '0', 2) > 0) {
            throw new DomainException('An allocated vendor credit cannot be voided.');
        }
        $vendor = $this->vendor()->lockForUpdate()->first();
        if ($persisted === null && $this->team_id === null) {
            $this->team_id = $vendor?->team_id;
        }
        if ($vendor === null || $this->team_id === null || (int) $this->team_id < 1
            || (string) $vendor->team_id !== (string) $this->team_id) {
            throw new DomainException('The credit vendor must belong to the credit team.');
        }
        $persisted?->authorizeAllocationActor();
        $this->authorizeAllocationActor();

        $this->total_amount = $total;
        $this->amount_applied = $applied;
        $this->amount_remaining = bcsub($total, $applied, 2);
        $this->status = $void ? 'void' : (bccomp($applied, '0', 2) > 0
            ? (bccomp($applied, $total, 2) === 0 ? 'applied' : 'partial')
            : ($this->status === 'draft' ? 'draft' : 'open'));
    }

    public function authorizeAllocationActor(): void
    {
        if (! auth()->check() && request()->route() === null) {
            return;
        }
        $identity = auth()->user();
        $actor = $identity instanceof User ? (new User())->setConnection($this->getConnectionName())->newQuery()
            ->whereKey($identity->getKey())->lockForUpdate()->first() : null;
        $teamId = (int) $this->team_id;
        $team = (new Team())->setConnection($this->getConnectionName())->newQuery()->whereKey($teamId)->where('status', 'active')->lockForUpdate()->first();
        if ($actor === null || $team === null || (int) $actor->current_team_id !== $teamId) {
            throw new DomainException('Credit allocation requires the persisted selected team.');
        }
        if ((int) $team->user_id !== (int) $actor->getKey()
            && PersistedTeamAccess::activeMemberships((int) $actor->getKey(), $this->getConnection())->where('team_id', $teamId)
                ->whereIn('role', ['admin', 'accountant'])->lockForUpdate()->first() === null) {
            throw new DomainException('Credit allocation requires a current accounting team role.');
        }
    }

    /**
     * Generate unique vendor credit number
     */
    private static function generateCreditNumber(): string
    {
        $lastCredit = self::orderBy('vendor_credit_id', 'desc')->first();
        $nextNumber = $lastCredit ? ((int) substr((string) $lastCredit->vendor_credit_number, 3)) + 1 : 1;

        return 'VC-'.str_pad((string) $nextNumber, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Get the vendor that owns the credit
     *
     * @return BelongsTo<Vendor, $this>
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    /**
     * Get the original bill this credit is for (if any)
     */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id', 'bill_id');
    }

    /**
     * Get the tax rate for the credit
     */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id', 'tax_rate_id');
    }

    /**
     * Get the line items for the vendor credit
     */
    public function items(): HasMany
    {
        return $this->hasMany(VendorCreditItem::class, 'vendor_credit_id', 'vendor_credit_id');
    }

    /**
     * Get applications of this credit to bills
     */
    public function applications(): HasMany
    {
        return $this->hasMany(VendorCreditApplication::class, 'vendor_credit_id', 'vendor_credit_id');
    }

    /**
     * Calculate totals from line items
     */
    public function calculateTotals(): void
    {
        $subtotal = '0.00';
        foreach ($this->items()->cursor() as $item) {
            $subtotal = bcadd($subtotal, self::canonicalAmount($item->getRawOriginal('amount')), 2);
        }
        $this->subtotal_amount = $subtotal;

        $rate = $this->taxRate()->first();
        $tax = $rate === null ? '0.0000' : bcdiv(bcmul($subtotal, (string) $rate->getRawOriginal('rate'), 4), '100', 4);
        $this->tax_amount = bcadd($tax, '0.005', 2);

        $this->total_amount = bcadd($subtotal, (string) $this->tax_amount, 2);
        $this->save();
    }

    /**
     * Apply credit to a bill
     */
    public function applyToBill(int $billId, int|float|string $amount): void
    {
        $application = $this->applications()->create([
            'bill_id' => $billId,
            'amount_applied' => $amount,
            'application_date' => now(),
        ]);
        if (! $application->exists) {
            throw new DomainException('The vendor credit application could not be saved.');
        }

        $this->refresh();
    }

    /**
     * Void the vendor credit
     */
    public function void(): void
    {
        $this->status = 'void';
        if (! $this->save()) {
            throw new DomainException('The vendor credit could not be voided.');
        }
    }

    /**
     * Check if the credit is fully applied
     */
    public function isFullyApplied(): bool
    {
        return $this->amount_remaining <= 0;
    }
}

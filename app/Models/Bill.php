<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Approvable;
use App\Concerns\HasDocuments;
use App\Concerns\HasPayableLedgerPosting;
use App\Concerns\Recurring;
use App\Contracts\ApprovableRecord;
use App\Contracts\Documentable;
use App\Exceptions\ApprovalDeniedException;
use App\Traits\IsTenantModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * @property int|null $team_id
 * @property int|null $journal_entry_id
 * @property-read Team|null $team
 * @property string|null $payment_status
 * @property \Illuminate\Support\Carbon|null $due_date
 * @property-read TaxRate|null $taxRate
 * @property-read Collection<int, BillItem> $items
 * @property string|null $xero_id
 * @property string|null $sage_id
 * @property-read Vendor|null $vendor
 */
class Bill extends Model implements ApprovableRecord, Documentable
{
    use Approvable {
        markApproved as private markApprovedWithEvidence;
    }
    use HasDocuments;
    use HasFactory, SoftDeletes;
    use HasPayableLedgerPosting;
    use IsTenantModel;
    use Recurring;

    #[\Override]
    protected $primaryKey = 'bill_id';

    #[\Override]
    protected $fillable = [
        'vendor_id',
        'bill_number',
        'bill_date',
        'due_date',
        'subtotal_amount',
        'tax_amount',
        'total_amount',
        'amount_paid',
        'tax_rate_id',
        'status',
        'payment_status',
        'purchase_order_id',
        'reference_number',
        'notes',
        'document_path',
        'approved_by',
        'approved_at',
        'approval_status',
        'rejection_reason',
        'team_id',
        'is_recurring',
        'recurrence_frequency',
        'recurrence_start',
        'recurrence_end',
        'last_generated',
        'qbo_id',
        'qbo_sync_token',
        'xero_id',
        'sage_id',
    ];

    #[\Override]
    protected $casts = [
        'journal_entry_id' => 'integer',
        'bill_date' => 'date',
        'due_date' => 'date',
        'subtotal_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'approved_at' => 'datetime',
        'is_recurring' => 'boolean',
        'recurrence_start' => 'date',
        'recurrence_end' => 'date',
        'last_generated' => 'date',
    ];

    #[\Override]
    protected $attributes = ['total_amount' => '0.00'];

    protected function payableLedgerTeamId(): int
    {
        return (int) $this->team_id;
    }

    protected function payableLedgerReference(): string
    {
        return 'bill:'.$this->getKey();
    }

    protected function payableLedgerImmutableFields(): array
    {
        return ['vendor_id', 'team_id', 'bill_number', 'bill_date', 'due_date', 'subtotal_amount',
            'tax_amount', 'total_amount', 'tax_rate_id', 'purchase_order_id', 'reference_number'];
    }

    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $this->assertAllocationHistory();

            return parent::save($options);
        });
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->getConnection()->transaction(function () use ($options, $uniqueBy): bool {
            $this->assertAllocationHistory();

            return parent::saveOrIgnore($options, $uniqueBy);
        });
    }

    #[\Override]
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            $this->assertAllocationHistory(deleting: true);

            return parent::delete();
        });
    }

    private function assertAllocationHistory(bool $deleting = false): void
    {
        $this->assertPayableLedgerHistory($deleting);
        if ($this->exists && $this->newQueryWithoutScopes()
            ->whereKey($this->getRawOriginal($this->getKeyName()))->whereNotNull('journal_entry_id')->exists()
            && $this->isDirty('status') && ! in_array($this->status, ['open', 'overdue', 'paid'], true)) {
            throw new \DomainException('A posted bill cannot be made draft or void.');
        }
        if (! $this->exists) {
            return;
        }

        $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
        $persisted = $this->newQuery()->withTrashed()->whereKey($key)->lockForUpdate()->firstOrFail();
        if ($deleting && $persisted->payments()->exists()) {
            throw new \DomainException('A bill with cash settlement history cannot be deleted.');
        }
        $applications = (new VendorCreditApplication())->setConnection($this->getConnectionName())->newQuery()
            ->where('bill_id', $key)->get();
        if ($applications->isEmpty()) {
            return;
        }
        if ($deleting || $this->isDirty($this->getKeyName())) {
            throw new \DomainException('An allocated bill cannot be deleted or change its identity.');
        }

        $dirty = $this->getDirty();
        foreach (['vendor_id', 'team_id'] as $attribute) {
            $effective = array_key_exists($attribute, $dirty) ? $this->getAttribute($attribute) : $persisted->getAttribute($attribute);
            if ((string) $effective !== (string) $persisted->getAttribute($attribute)
                || (string) $persisted->getAttribute($attribute) !== (string) $this->getRawOriginal($attribute)) {
                throw new \DomainException('An allocated bill cannot change vendor or team; reload stale ownership.');
            }
        }

        $credits = '0.00';
        foreach ($applications as $application) {
            $credits = bcadd($credits, VendorCredit::canonicalAmount($application->getRawOriginal('amount_applied'), positive: true), 2);
        }
        $payments = '0.00';
        foreach ($persisted->payments()->cursor() as $payment) {
            $payments = bcadd($payments, VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true), 2);
        }

        $raw = $this->getAttributes();
        $total = VendorCredit::canonicalAmount($raw['total_amount'] ?? null);
        $paid = VendorCredit::canonicalAmount($raw['amount_paid'] ?? $persisted->getRawOriginal('amount_paid') ?? '0.00');
        $total = array_key_exists('total_amount', $dirty) ? $total : VendorCredit::canonicalAmount($persisted->getRawOriginal('total_amount'));
        $paid = array_key_exists('amount_paid', $dirty) ? $paid : VendorCredit::canonicalAmount($persisted->getRawOriginal('amount_paid') ?? '0.00');
        if (array_key_exists('amount_paid', $dirty) && bccomp($paid, $payments, 2) !== 0) {
            throw new \DomainException('Allocated bill payments must match the persisted payment records.');
        }
        $settled = bcadd($credits, bccomp($paid, $payments, 2) > 0 ? $paid : $payments, 2);
        if (bccomp($settled, $total, 2) > 0) {
            throw new \DomainException('The bill total cannot be less than its persisted payments and credit applications.');
        }
        $fullySettled = bccomp($settled, $total, 2) === 0;
        $status = array_key_exists('status', $dirty) ? $this->status : $persisted->status;
        $paymentStatus = array_key_exists('payment_status', $dirty) ? $this->payment_status : $persisted->payment_status;
        if (((($status === 'paid') || ($paymentStatus === 'paid')) && ! $fullySettled)
            || (array_key_exists('status', $dirty) && ! in_array($status, ['open', 'overdue', 'paid'], true))
            || (array_key_exists('payment_status', $dirty) && ! in_array($paymentStatus, ['partial', 'paid'], true))
            || ($this->isDirty('deleted_at') && $this->deleted_at !== null)) {
            throw new \DomainException('Allocated bill status must preserve its persisted settlement history.');
        }
    }

    // Recurrence hooks (App\Concerns\Recurring)
    protected function recurringNumberColumn(): ?string
    {
        return 'bill_number';
    }

    protected function recurringItemsRelation(): ?string
    {
        return 'items';
    }

    /**
     * @return array<string, mixed>
     *
     * status='draft' holds for a current-period occurrence; the `saving` hook
     * deliberately escalates it to 'overdue' for back-dated catch-up bills whose
     * due_date is already past (a bill dated months ago genuinely is overdue).
     */
    protected function recurringDraftAttributes(): array
    {
        return [
            'payment_status' => 'unpaid',
            'status' => 'draft',
            'approval_status' => 'pending',
            'approved_by' => null,
            'approved_at' => null,
            'amount_paid' => 0,
        ];
    }

    protected function recurringDateColumns(Carbon $date): array
    {
        return [
            'bill_date' => $date->copy(),
            'due_date' => $date->copy()->addDays(30),
        ];
    }

    // Relationships
    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function taxRate()
    {
        // Explicit keys: TaxRate's PK is tax_rate_id, so Laravel's guessed FK
        // (tax_rate_tax_rate_id) is wrong and would always resolve to null.
        return $this->belongsTo(TaxRate::class, 'tax_rate_id', 'tax_rate_id');
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id', 'purchase_order_id');
    }

    public function items()
    {
        return $this->hasMany(BillItem::class, 'bill_id', 'bill_id');
    }

    /** @return HasMany<BillPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(BillPayment::class, 'bill_id', 'bill_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    // Calculated Attributes
    public function getAmountDueAttribute(): string
    {
        $source = $this->exists ? $this->newQuery()->withTrashed()
            ->whereKey($this->getRawOriginal($this->getKeyName(), $this->getKey()))->firstOrFail() : $this;
        $cash = '0.00';
        $credits = '0.00';
        if ($source->exists) {
            foreach ($source->payments()->cursor() as $payment) {
                $cash = bcadd($cash, VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true), 2);
            }
            foreach ((new VendorCreditApplication())->setConnection($this->getConnectionName())->newQuery()->where('bill_id', $source->getKey())->cursor() as $application) {
                $credits = bcadd($credits, VendorCredit::canonicalAmount($application->getRawOriginal('amount_applied'), positive: true), 2);
            }
        }
        $headerCash = VendorCredit::canonicalAmount($source->getAttributes()['amount_paid'] ?? '0.00');
        $cash = bccomp($headerCash, $cash, 2) > 0 ? $headerCash : $cash;

        return bcsub(VendorCredit::canonicalAmount($source->getAttributes()['total_amount'] ?? '0.00'), bcadd($cash, $credits, 2), 2);
    }

    public function getDaysOverdueAttribute(): int
    {
        if ($this->payment_status === 'paid' || ! $this->due_date) {
            return 0;
        }

        $daysOverdue = Carbon::today()->diffInDays($this->due_date->copy()->startOfDay(), false);

        return max(0, (int) -$daysOverdue);
    }

    public function getIsOverdueAttribute(): bool
    {
        return $this->days_overdue > 0;
    }

    // Business Logic Methods
    public function calculateTax()
    {
        if (! $this->taxRate) {
            $this->tax_amount = $this->items()->sum('tax_amount');
            $this->total_amount = $this->subtotal_amount + $this->tax_amount;

            return (float) $this->tax_amount;
        }

        $baseAmount = $this->subtotal_amount;
        $previousTaxes = 0;

        if ($this->taxRate->is_compound) {
            $nonCompoundTaxes = TaxRate::where('team_id', $this->team_id)
                ->where('is_active', true)
                ->where('is_compound', false)
                ->get();

            foreach ($nonCompoundTaxes as $tax) {
                $previousTaxes += $tax->calculateTax($baseAmount);
            }
        }

        $taxAmount = $this->taxRate->calculateTax($baseAmount, $previousTaxes);
        $this->tax_amount = $taxAmount;
        $this->total_amount = $this->subtotal_amount + $taxAmount;

        return $taxAmount;
    }

    public function calculateTotals(): void
    {
        $this->subtotal_amount = $this->items()->sum('amount');
        $this->calculateTax();
        $this->save();
    }

    public function recordPayment(array $paymentData): BillPayment
    {
        if (! $this->exists || $this->isDirty($this->getKeyName())) {
            throw new \DomainException('Bill payments require an unchanged persisted bill identity.');
        }
        $payment = $this->payments()->create($paymentData);
        if (! $payment->exists) {
            throw new \DomainException('Bill payment could not be persisted.');
        }
        $this->refresh();

        return $payment;
    }

    public function approvalAmount(): float
    {
        return (float) $this->total_amount;
    }

    public function approve(): void
    {
        $this->markApproved();
    }

    public function markApproved(): void
    {
        $this->getConnection()->transaction(function (): void {
            $this->markApprovedWithEvidence();
            if ($this->status === 'draft') {
                $this->status = 'open';
                if (! $this->save()) {
                    throw new ApprovalDeniedException('The approved bill could not be opened.');
                }
            }
        });
    }

    public function reject(?string $reason): void
    {
        $this->markRejected($reason);
    }

    public function markAsVoid(): void
    {
        $this->update([
            'status' => 'void',
        ]);
    }

    // Scopes
    public function scopeOverdue($query)
    {
        return $query->where('payment_status', '!=', 'paid')
            ->whereDate('due_date', '<', today()->toDateString());
    }

    public function scopeUnpaid($query)
    {
        return $query->where('payment_status', '!=', 'paid');
    }

    public function scopeByVendor($query, $vendorId)
    {
        return $query->where('vendor_id', $vendorId);
    }

    // Auto-generate bill number on creation
    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($bill): void {
            if (empty($bill->bill_number)) {
                $bill->bill_number = static::generateBillNumber();
            }
            if (empty($bill->approval_status)) {
                $bill->approval_status = 'pending';
            }
            if (empty($bill->status)) {
                $bill->status = 'draft';
            }
            if (empty($bill->payment_status)) {
                $bill->payment_status = 'unpaid';
            }
        });

        // Update status when due date passes
        static::saving(function ($bill): void {
            if (($bill->isDirty('due_date') || $bill->isDirty('payment_status')) && $bill->getDaysOverdueAttribute() > 0) {
                $bill->status = 'overdue';
            }
        });
    }

    public static function generateBillNumber(): string
    {
        $prefix = 'BILL';
        $year = date('Y');
        $lastBill = static::whereYear('created_at', $year)
            ->orderBy('bill_number', 'desc')
            ->first();

        if (! $lastBill) {
            $number = 1;
        } else {
            // Extract number from bill_number (e.g., BILL2026-0001)
            $parts = explode('-', (string) $lastBill->bill_number);
            $number = isset($parts[1]) ? ((int) $parts[1]) + 1 : 1;
        }

        return $prefix.$year.'-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }
}

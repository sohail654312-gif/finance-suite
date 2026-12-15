<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasDocuments;
use App\Contracts\Documentable;
use App\Support\PersistedTeamAccess;
use App\Traits\IsTenantModel;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * @property int|null $team_id
 * @property string|null $qbo_id
 * @property string|null $xero_id
 * @property string|null $sage_id
 * @property-read TaxRate|null $taxRate
 * @property-read Collection<int, CreditMemoItem> $items
 */
class CreditMemo extends Model implements Documentable
{
    use HasDocuments;
    use HasFactory, SoftDeletes;
    use IsTenantModel;

    #[\Override]
    protected $primaryKey = 'credit_memo_id';

    #[\Override]
    protected $fillable = [
        'team_id',
        'customer_id',
        'invoice_id',
        'credit_memo_number',
        'credit_memo_date',
        'subtotal_amount',
        'tax_amount',
        'total_amount',
        'amount_applied',
        'tax_rate_id',
        'status',
        'reason',
        'notes',
        'document_path',
        'qbo_id',
        'xero_id',
        'sage_id',
    ];

    #[\Override]
    protected $casts = [
        'credit_memo_date' => 'date',
        'subtotal_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_applied' => 'decimal:2',
    ];

    #[\Override]
    protected $attributes = [
        'subtotal_amount' => '0.00',
        'tax_amount' => '0.00',
        'total_amount' => '0.00',
        'amount_applied' => '0.00',
    ];

    private bool $refreshingApplications = false;

    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $this->assertApplicationHistory();

            return parent::save($options);
        });
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->getConnection()->transaction(function () use ($options, $uniqueBy): bool {
            $this->assertApplicationHistory();

            return parent::saveOrIgnore($options, $uniqueBy);
        });
    }

    #[\Override]
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            $this->assertApplicationHistory(deleting: true);

            return parent::delete();
        });
    }

    public function hasApplicationHistory(): bool
    {
        return $this->getConnection()->table('credit_memo_applications')
            ->where('credit_memo_id', $this->getRawOriginal($this->getKeyName(), $this->getKey()))->exists();
    }

    public function applicationTotal(): string
    {
        $total = '0.00';
        foreach ($this->applications()->cursor() as $application) {
            $total = bcadd($total, VendorCredit::canonicalAmount($application->getRawOriginal('amount_applied'), positive: true), 2);
        }

        return $total;
    }

    public function refreshApplicationTotals(): void
    {
        $this->amount_applied = $this->applicationTotal();
        $this->status = bccomp((string) $this->amount_applied, VendorCredit::canonicalAmount($this->getRawOriginal('total_amount')), 2) >= 0 ? 'applied' : 'open';
        $this->refreshingApplications = true;
        try {
            if (! $this->save()) {
                throw new DomainException('Credit memo application totals could not be persisted.');
            }
        } finally {
            $this->refreshingApplications = false;
        }
    }

    private function assertApplicationHistory(bool $deleting = false): void
    {
        if (! $this->exists) {
            return;
        }
        $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
        $persisted = $this->newQuery()->withTrashed()->whereKey($key)->lockForUpdate()->firstOrFail();
        if (! $persisted->hasApplicationHistory()) {
            return;
        }
        if ($deleting || $this->isDirty($this->getKeyName()) || ($this->isDirty('deleted_at') && $this->deleted_at !== null)) {
            throw new DomainException('A credit memo with application history cannot be deleted or change identity.');
        }
        $rawTotal = VendorCredit::canonicalAmount($this->getAttributes()['total_amount'] ?? null);
        $dirty = $this->getDirty();
        foreach (['customer_id', 'team_id', 'invoice_id'] as $attribute) {
            $effective = array_key_exists($attribute, $dirty) ? $this->getAttribute($attribute) : $persisted->getAttribute($attribute);
            if ((string) $effective !== (string) $persisted->getAttribute($attribute)
                || (string) $persisted->getAttribute($attribute) !== (string) $this->getRawOriginal($attribute)) {
                throw new DomainException('Allocated credit memo ownership and source invoice cannot change; reload stale linkage.');
            }
        }
        $customerOwned = (new Customer())->setConnection($this->getConnectionName())->newQuery()
            ->whereKey($persisted->customer_id)->where('team_id', $persisted->team_id)->exists();
        $sourceInvoiceOwned = $persisted->invoice_id === null || (new Invoice())->setConnection($this->getConnectionName())->newQuery()
            ->whereKey($persisted->invoice_id)->where('customer_id', $persisted->customer_id)->where('team_id', $persisted->team_id)->exists();
        $foreignApplication = $this->getConnection()->table('credit_memo_applications as applications')
            ->leftJoin('invoices', 'invoices.id', '=', 'applications.invoice_id')
            ->where('applications.credit_memo_id', $key)->where(function ($query) use ($persisted): void {
                $query->whereNull('invoices.id')->orWhereNull('invoices.team_id')
                    ->orWhere('invoices.team_id', '!=', $persisted->team_id)
                    ->orWhere('invoices.customer_id', '!=', $persisted->customer_id);
            })->exists();
        if ((int) $persisted->team_id < 1 || ! $customerOwned || ! $sourceInvoiceOwned || $foreignApplication) {
            throw new DomainException('Allocated credit memo references must retain the same customer and team.');
        }
        $applied = $persisted->applicationTotal();
        if (! $this->refreshingApplications && bccomp(VendorCredit::canonicalAmount($persisted->getRawOriginal('amount_applied')), $applied, 2) !== 0) {
            throw new DomainException('Credit memo history does not match its applied summary; reconcile before changing it.');
        }
        $total = array_key_exists('total_amount', $dirty) ? $rawTotal : VendorCredit::canonicalAmount($persisted->getRawOriginal('total_amount'));
        if (bccomp($total, $applied, 2) < 0) {
            throw new DomainException('Credit memo total cannot be less than its applications.');
        }
        $status = array_key_exists('status', $dirty) ? $this->status : $persisted->status;
        $expectedStatus = bccomp($applied, $total, 2) === 0 ? 'applied' : 'open';
        if ($status !== $expectedStatus) {
            throw new DomainException('Allocated credit memo status must preserve its application history.');
        }
        $persisted->authorizeCreditActor();
        $this->amount_applied = $applied;
        $this->status = $expectedStatus;
    }

    public function authorizeCreditActor(): void
    {
        if (! auth()->check() && request()->route() === null) {
            return;
        }
        $identity = auth()->user();
        $actor = $identity instanceof User ? (new User())->setConnection($this->getConnectionName())->newQuery()
            ->whereKey($identity->getKey())->lockForUpdate()->first() : null;
        $teamId = (int) $this->team_id;
        $team = (new Team())->setConnection($this->getConnectionName())->newQuery()->whereKey($teamId)->where('status', 'active')->lockForUpdate()->first();
        if ($teamId < 1 || $actor === null || $team === null || (int) $actor->current_team_id !== $teamId) {
            throw new DomainException('Credit memo changes require the persisted selected team.');
        }
        if ((int) $team->user_id !== (int) $actor->getKey()
            && PersistedTeamAccess::activeMemberships((int) $actor->getKey(), $this->getConnection())->where('team_id', $teamId)
                ->whereIn('role', ['admin', 'accountant'])->lockForUpdate()->first() === null) {
            throw new DomainException('Credit memo changes require a current accounting team role.');
        }
    }

    // Relationships
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function taxRate()
    {
        // Explicit keys: TaxRate's PK is tax_rate_id, so Laravel's guessed FK
        // (tax_rate_tax_rate_id) is wrong and would always resolve to null.
        return $this->belongsTo(TaxRate::class, 'tax_rate_id', 'tax_rate_id');
    }

    public function items()
    {
        return $this->hasMany(CreditMemoItem::class, 'credit_memo_id', 'credit_memo_id');
    }

    /** @return HasMany<CreditMemoApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(CreditMemoApplication::class, 'credit_memo_id', 'credit_memo_id');
    }

    // Calculated Attributes
    public function getAmountRemainingAttribute(): string
    {
        $source = $this->exists ? $this->newQuery()->withTrashed()
            ->whereKey($this->getRawOriginal($this->getKeyName(), $this->getKey()))->firstOrFail() : $this;
        $applied = VendorCredit::canonicalAmount($source->getAttributes()['amount_applied'] ?? '0.00');
        $rows = $source->exists ? $source->applicationTotal() : '0.00';

        return bcsub(VendorCredit::canonicalAmount($source->getAttributes()['total_amount'] ?? '0.00'), bccomp($applied, $rows, 2) > 0 ? $applied : $rows, 2);
    }

    public function getIsFullyAppliedAttribute(): bool
    {
        return bccomp($this->amount_remaining, '0.00', 2) <= 0;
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
        if ($this->hasApplicationHistory() && $this->status !== 'void') {
            $this->status = bccomp($this->applicationTotal(), VendorCredit::canonicalAmount($this->getAttributes()['total_amount']), 2) === 0 ? 'applied' : 'open';
        }
        if (! $this->save()) {
            throw new DomainException('Credit memo totals could not be persisted.');
        }
    }

    public function applyToInvoice(int $invoiceId, mixed $amount, mixed $applicationDate = null): CreditMemoApplication
    {
        $amount = VendorCredit::canonicalAmount($amount, positive: true);

        return $this->getConnection()->transaction(function () use ($invoiceId, $amount, $applicationDate): CreditMemoApplication {
            if (! $this->exists || $this->isDirty($this->getKeyName())) {
                throw new DomainException('Credit applications require an unchanged persisted memo identity.');
            }
            $source = $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName()))->lockForUpdate()->firstOrFail();
            if (bccomp($source->amount_remaining, $amount, 2) < 0) {
                throw new DomainException('Cannot apply more than the remaining credit memo amount.');
            }
            $invoice = (new Invoice())->setConnection($this->getConnectionName())->newQuery()->whereKey($invoiceId)->first();
            if ($invoice === null) {
                throw new DomainException('Invoice not found.');
            }
            if ((string) $invoice->customer_id !== (string) $source->customer_id) {
                throw new DomainException('Credit memo and invoice must belong to the same customer.');
            }
            $application = $source->applications()->create(['invoice_id' => $invoiceId,
                'amount_applied' => $amount, 'application_date' => $applicationDate ?? now()]);
            if (! $application->exists) {
                throw new DomainException('Credit memo application could not be persisted.');
            }
            $this->refresh();

            return $application;
        });
    }

    public function markAsVoid(): void
    {
        $this->update([
            'status' => 'void',
        ]);
    }

    // Scopes
    public function scopeOpen($query)
    {
        return $query->where('status', 'open')
            ->whereRaw('amount_applied < total_amount');
    }

    public function scopeByCustomer($query, $customerId)
    {
        return $query->where('customer_id', $customerId);
    }

    public function scopeByInvoice($query, $invoiceId)
    {
        return $query->where('invoice_id', $invoiceId);
    }

    // Auto-generate credit memo number
    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($creditMemo): void {
            if (empty($creditMemo->credit_memo_number)) {
                $creditMemo->credit_memo_number = static::generateCreditMemoNumber();
            }
            if (empty($creditMemo->status)) {
                $creditMemo->status = 'draft';
            }
        });
    }

    public static function generateCreditMemoNumber(): string
    {
        $prefix = 'CM';
        $year = date('Y');
        $lastCreditMemo = static::whereYear('created_at', $year)
            ->orderBy('credit_memo_number', 'desc')
            ->first();

        if (! $lastCreditMemo) {
            $number = 1;
        } else {
            $parts = explode('-', (string) $lastCreditMemo->credit_memo_number);
            $number = isset($parts[1]) ? ((int) $parts[1]) + 1 : 1;
        }

        return $prefix.$year.'-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }
}

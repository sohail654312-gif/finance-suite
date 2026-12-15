<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\PersistedTeamAccess;
use App\Traits\IsTenantModel;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Delayed Charge Model
 *
 * Records future charges to be added to a customer's invoice later.
 * Delayed charges don't affect accounts receivable or income until converted to an invoice.
 * Useful for tracking billable work that will be invoiced in the future.
 *
 * @property int|null $team_id
 * @property int $delayed_charge_id
 * @property int $customer_id
 * @property string $charge_date
 * @property string $description
 * @property int $quantity
 * @property float|string $unit_price
 * @property float|string $amount
 * @property int|null $invoice_id
 * @property string $status
 */
class DelayedCharge extends Model
{
    use HasFactory, SoftDeletes;
    use IsTenantModel;

    #[\Override]
    protected $primaryKey = 'delayed_charge_id';

    #[\Override]
    protected $fillable = [
        'customer_id',
        'charge_date',
        'description',
        'quantity',
        'unit_price',
        'amount',
        'account_id',
        'invoice_id',
        'notes',
        'status',
    ];

    #[\Override]
    protected $casts = [
        'charge_date' => 'date',
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    #[\Override]
    protected $attributes = [
        'status' => 'pending',
        'quantity' => 1,
    ];

    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($charge): void {
            if ($charge->isDirty(['quantity', 'unit_price']) || ! isset($charge->amount)) {
                $charge->amount = bcmul((string) $charge->quantity, (string) $charge->unit_price, 2);
            }
        });

        static::created(function ($charge): void {
            if (empty($charge->status)) {
                $charge->status = 'pending';
                $charge->saveQuietly();
            }
        });
    }

    /**
     * Get the customer that owns the delayed charge
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    /**
     * Get the account for this charge
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id', 'id');
    }

    /**
     * Get the invoice this charge was added to (if any)
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'id');
    }

    /**
     * Add this delayed charge to an invoice
     */
    public function addToInvoice(int $invoiceId): void
    {
        $this->getConnection()->transaction(function () use ($invoiceId): void {
            $charge = $this->pendingForUpdate();
            $invoice = Invoice::query()->whereKey($invoiceId)->where('team_id', $charge->team_id)
                ->where('customer_id', $charge->customer_id)->lockForUpdate()->first();
            if ($invoice === null || $invoice->journal_entry_id !== null || $invoice->payment_status !== 'pending'
                || $invoice->approval_status === 'approved' || $invoice->approvalRequest()->exists()) {
                throw new DomainException('Select an unposted invoice for the same customer that has not entered approval.');
            }
            if ($charge->account_id !== null && ! Account::whereKey($charge->account_id)->where('team_id', $charge->team_id)->exists()) {
                throw new DomainException('The delayed charge account must belong to this workspace.');
            }
            $existing = $invoice->items()->get()->reduce(fn (string $total, InvoiceItem $item): string => bcadd(
                $total, VendorCredit::canonicalAmount($item->getRawOriginal('amount')), 2
            ), '0.00');
            if (bccomp($existing, VendorCredit::canonicalAmount($invoice->getRawOriginal('total_amount')), 2) !== 0) {
                throw new DomainException('Existing invoice lines do not support the stored total.');
            }
            $amount = VendorCredit::canonicalAmount($charge->getRawOriginal('amount'), positive: true);
            if ($charge->quantity < 1 || bccomp(bcmul((string) $charge->quantity, (string) $charge->unit_price, 2), $amount, 2) !== 0) {
                throw new DomainException('The stored delayed charge amount does not match its quantity and unit price.');
            }

            $line = $invoice->items()->make(['account_id' => $charge->account_id, 'description' => $charge->description,
                'quantity' => $charge->quantity, 'unit_price' => $charge->unit_price]);
            if (! $line->save() || bccomp((string) $line->fresh()->amount, $amount, 2) !== 0
                || bccomp((string) $invoice->fresh()->total_amount, bcadd($existing, $amount, 2), 2) !== 0) {
                throw new DomainException('The invoice line and its revised subtotal could not be verified.');
            }
            if (! $charge->update(['invoice_id' => $invoice->getKey(), 'status' => 'invoiced'])) {
                throw new DomainException('The delayed charge link could not be recorded.');
            }
        });
        $this->refresh();
    }

    private function pendingForUpdate(): self
    {
        $charge = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
        abort_unless(PersistedTeamAccess::canWriteRecord($charge), 403);
        if ($charge->status === 'invoiced' || $charge->invoice_id !== null) {
            throw new DomainException('Delayed charge has already been invoiced.');
        }
        if (! $charge->isPending()) {
            throw new DomainException('Only a pending charge can be changed.');
        }

        return $charge;
    }

    /**
     * Check if charge is pending
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if charge has been invoiced
     */
    public function isInvoiced(): bool
    {
        return $this->status === 'invoiced';
    }

    /**
     * Void the delayed charge
     */
    public function void(): void
    {
        $this->getConnection()->transaction(function (): void {
            $charge = $this->pendingForUpdate();
            if (! $charge->update(['status' => 'void'])) {
                throw new DomainException('The delayed charge could not be voided.');
            }
        });
        $this->refresh();
    }
}

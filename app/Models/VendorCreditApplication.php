<?php

declare(strict_types=1);

namespace App\Models;

use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Vendor Credit Application Model
 *
 * Tracks the application of vendor credits to bills
 *
 * @property int $application_id
 * @property int $vendor_credit_id
 * @property int $bill_id
 * @property float|string $amount_applied
 * @property Carbon $application_date
 */
class VendorCreditApplication extends Model
{
    use HasFactory;

    #[\Override]
    protected $primaryKey = 'application_id';

    #[\Override]
    protected $fillable = [
        'vendor_credit_id',
        'bill_id',
        'amount_applied',
        'application_date',
    ];

    #[\Override]
    protected $casts = [
        'amount_applied' => 'decimal:2',
        'application_date' => 'date',
    ];

    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->allocate(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->allocate(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    #[\Override]
    public function delete(): ?bool
    {
        throw new DomainException('Credit applications are immutable; correction requires a controlled reversal.');
    }

    private function allocate(Closure $persist): bool
    {
        if ($this->exists) {
            throw new DomainException('Credit applications are immutable; correction requires a controlled reversal.');
        }

        // Read the raw input before the decimal cast can round an invalid amount.
        $amount = VendorCredit::canonicalAmount($this->getAttributes()['amount_applied'] ?? null, positive: true);

        return $this->getConnection()->transaction(function () use ($persist, $amount): bool {
            $credit = (new VendorCredit())->setConnection($this->getConnectionName())->newQuery()
                ->whereKey($this->vendor_credit_id)->lockForUpdate()->first();
            $bill = (new Bill())->setConnection($this->getConnectionName())->newQuery()
                ->whereKey($this->bill_id)->lockForUpdate()->first();
            if ($credit === null || $bill === null || $credit->team_id === null || (int) $credit->team_id < 1
                || (string) $credit->team_id !== (string) $bill->team_id
                || (string) $credit->vendor_id !== (string) $bill->vendor_id) {
                throw new DomainException('Credit applications require a bill from the same team and vendor.');
            }

            $vendor = (new Vendor())->setConnection($this->getConnectionName())->newQuery()
                ->whereKey($credit->vendor_id)->lockForUpdate()->first();
            if ($vendor === null || (string) $vendor->team_id !== (string) $credit->team_id) {
                throw new DomainException('The credit vendor must belong to the allocation team.');
            }
            $credit->authorizeAllocationActor();
            if (! in_array($credit->status, ['open', 'partial'], true)
                || in_array($bill->status, ['draft', 'void', 'paid'], true)
                || $bill->payment_status === 'paid') {
                throw new DomainException('Only an open credit and unpaid bill may be allocated.');
            }

            $creditApplied = $this->sumApplications('vendor_credit_id', (int) $credit->getKey());
            $billApplied = $this->sumApplications('bill_id', (int) $bill->getKey());
            $creditTotal = VendorCredit::canonicalAmount($credit->getRawOriginal('total_amount'), positive: true);
            $billTotal = VendorCredit::canonicalAmount($bill->getRawOriginal('total_amount'), positive: true);
            $billPaid = VendorCredit::canonicalAmount($bill->getRawOriginal('amount_paid') ?? '0.00');
            $cash = '0.00';
            foreach ((new BillPayment())->setConnection($this->getConnectionName())->newQuery()
                ->where('bill_id', $bill->getKey())->cursor() as $payment) {
                $cash = bcadd($cash, VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true), 2);
            }
            // Imported or SQL-divergent summaries must never hide real cash.
            // Keep a larger legacy summary conservative until it is reconciled.
            $billPaid = bccomp($cash, $billPaid, 2) > 0 ? $cash : $billPaid;
            if (bccomp(bcadd($creditApplied, $amount, 2), $creditTotal, 2) > 0
                || bccomp(bcadd(bcadd($billPaid, $billApplied, 2), $amount, 2), $billTotal, 2) > 0) {
                throw new DomainException('Credit application exceeds the remaining credit or unpaid bill balance.');
            }

            $this->amount_applied = $amount;
            $saved = $persist();
            if ($saved && ! $credit->save()) {
                throw new DomainException('Credit application summary could not be persisted.');
            }

            return $saved;
        });
    }

    private function sumApplications(string $column, int $id): string
    {
        $total = '0.00';
        foreach ($this->newQuery()->where($column, $id)->cursor() as $application) {
            $total = bcadd($total, VendorCredit::canonicalAmount($application->getRawOriginal('amount_applied'), positive: true), 2);
        }

        return $total;
    }

    /**
     * Get the vendor credit
     */
    public function vendorCredit(): BelongsTo
    {
        return $this->belongsTo(VendorCredit::class, 'vendor_credit_id', 'vendor_credit_id');
    }

    /**
     * Get the bill
     */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id', 'bill_id');
    }
}

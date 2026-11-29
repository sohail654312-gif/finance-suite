<?php

declare(strict_types=1);

namespace App\Models;

use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $application_id
 * @property int $credit_memo_id
 * @property int $invoice_id
 */
class CreditMemoApplication extends Model
{
    use HasFactory;

    #[\Override]
    protected $primaryKey = 'application_id';

    #[\Override]
    protected $fillable = ['credit_memo_id', 'invoice_id', 'amount_applied', 'application_date', 'notes'];

    #[\Override]
    protected $casts = ['amount_applied' => 'decimal:2', 'application_date' => 'date'];

    /** @return BelongsTo<CreditMemo, $this> */
    public function creditMemo(): BelongsTo
    {
        return $this->belongsTo(CreditMemo::class, 'credit_memo_id', 'credit_memo_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    #[\Override]
    public function save(array $options = []): bool
    {
        return (bool) $this->changeApplication(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return (bool) $this->changeApplication(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->changeApplication(fn (): ?bool => parent::delete(), deleting: true);
    }

    private function changeApplication(Closure $persist, bool $deleting = false): ?bool
    {
        $rawAmount = $deleting ? '0.00' : VendorCredit::canonicalAmount($this->getAttributes()['amount_applied'] ?? null, positive: true);

        return $this->getConnection()->transaction(function () use ($persist, $deleting, $rawAmount): ?bool {
            $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
            $snapshot = $this->exists ? $this->newQuery()->whereKey($key)->firstOrFail() : null;
            $memoId = $snapshot === null ? $this->credit_memo_id : $snapshot->credit_memo_id;
            $memo = (new CreditMemo())->setConnection($this->getConnectionName())->newQuery()->whereKey($memoId)->lockForUpdate()->first();
            if ($memo === null) {
                throw new DomainException('Credit applications require an active credit memo.');
            }
            $stored = $this->exists ? $this->newQuery()->whereKey($key)->lockForUpdate()->firstOrFail() : null;
            $dirty = $this->getDirty();
            if ($stored !== null && ($this->isDirty($this->getKeyName())
                || (string) $stored->credit_memo_id !== (string) $memoId
                || (string) $stored->credit_memo_id !== (string) $this->getRawOriginal('credit_memo_id')
                || (string) $stored->invoice_id !== (string) $this->getRawOriginal('invoice_id')
                || (array_key_exists('credit_memo_id', $dirty) && (string) $this->credit_memo_id !== (string) $stored->credit_memo_id)
                || (array_key_exists('invoice_id', $dirty) && (string) $this->invoice_id !== (string) $stored->invoice_id))) {
                throw new DomainException('Credit application identity and parent links cannot change; reload stale linkage.');
            }
            $invoiceId = $stored === null ? $this->invoice_id : $stored->invoice_id;
            $invoice = (new Invoice())->setConnection($this->getConnectionName())->newQuery()->whereKey($invoiceId)->lockForUpdate()->first();
            $customer = (new Customer())->setConnection($this->getConnectionName())->newQuery()->whereKey($memo->customer_id)->lockForUpdate()->first();
            if ($invoice === null || $customer === null || (int) $memo->team_id < 1
                || (string) $memo->team_id !== (string) $invoice->team_id
                || (string) $memo->team_id !== (string) $customer->team_id
                || (string) $memo->customer_id !== (string) $invoice->customer_id) {
                throw new DomainException('Credit memo and invoice must belong to the same customer and team.');
            }
            $memo->authorizeCreditActor();
            if (! in_array($memo->status, $stored === null ? ['open'] : ['open', 'applied'], true)) {
                throw new DomainException('Credit application changes require an open or applied credit memo.');
            }
            $current = $memo->applicationTotal();
            if (bccomp($current, VendorCredit::canonicalAmount($memo->getRawOriginal('amount_applied')), 2) !== 0) {
                throw new DomainException('Credit memo history does not match its applied summary; reconcile before changing it.');
            }
            $next = $stored === null ? $current : bcsub($current, VendorCredit::canonicalAmount($stored->getRawOriginal('amount_applied'), positive: true), 2);
            $amount = $stored !== null && ! array_key_exists('amount_applied', $dirty)
                ? VendorCredit::canonicalAmount($stored->getRawOriginal('amount_applied'), positive: true) : $rawAmount;
            if (! $deleting) {
                $next = bcadd($next, $amount, 2);
            }
            if (bccomp($next, VendorCredit::canonicalAmount($memo->getRawOriginal('total_amount'), positive: true), 2) > 0) {
                throw new DomainException('Cannot apply more than the remaining credit memo amount.');
            }
            if (! $deleting) {
                $this->amount_applied = $amount;
                $this->credit_memo_id = $memoId;
                $this->invoice_id = $invoiceId;
            }
            $saved = $persist();
            if ($saved) {
                $memo->refreshApplicationTotals();
            }

            return $saved;
        });
    }
}

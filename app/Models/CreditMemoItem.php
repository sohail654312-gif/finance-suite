<?php

declare(strict_types=1);

namespace App\Models;

use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property-read TaxRate|null $taxRate
 */
class CreditMemoItem extends Model
{
    use HasFactory;

    #[\Override]
    protected $primaryKey = 'item_id';

    #[\Override]
    protected $fillable = [
        'credit_memo_id',
        'description',
        'quantity',
        'unit_price',
        'amount',
        'tax_amount',
        'tax_rate_id',
    ];

    #[\Override]
    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
    ];

    #[\Override]
    public function save(array $options = []): bool
    {
        return (bool) $this->changeItem(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return (bool) $this->changeItem(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->changeItem(fn (): ?bool => parent::delete(), deleting: true);
    }

    private function changeItem(Closure $persist, bool $deleting = false): ?bool
    {
        return $this->getConnection()->transaction(function () use ($persist, $deleting): ?bool {
            $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
            $snapshot = $this->exists ? $this->newQuery()->whereKey($key)->firstOrFail() : null;
            $memoId = $snapshot === null ? $this->credit_memo_id : $snapshot->credit_memo_id;
            $memo = (new CreditMemo())->setConnection($this->getConnectionName())->newQuery()->whereKey($memoId)->lockForUpdate()->first();
            if ($memo === null) {
                throw new DomainException('Credit memo items require an active credit memo.');
            }
            $stored = $this->exists ? $this->newQuery()->whereKey($key)->lockForUpdate()->firstOrFail() : null;
            if ($stored !== null && ($this->isDirty($this->getKeyName())
                || (string) $stored->credit_memo_id !== (string) $memoId
                || (string) $stored->credit_memo_id !== (string) $this->getRawOriginal('credit_memo_id')
                || ($this->isDirty('credit_memo_id') && (string) $this->credit_memo_id !== (string) $stored->credit_memo_id))) {
                throw new DomainException('Credit memo item identity and parent cannot change; reload stale linkage.');
            }
            if ($memo->hasApplicationHistory()) {
                $memo->authorizeCreditActor();
            }
            $this->setRelation('creditMemo', $memo);
            if (! $deleting && $this->isDirty(['quantity', 'unit_price'])) {
                $this->calculateAmount();
            }
            $saved = $persist();
            if ($saved) {
                $memo->calculateTotals();
            }

            return $saved;
        });
    }

    // Relationships
    public function creditMemo()
    {
        return $this->belongsTo(CreditMemo::class, 'credit_memo_id', 'credit_memo_id');
    }

    public function taxRate()
    {
        // Explicit keys: TaxRate's PK is tax_rate_id, so Laravel's guessed FK
        // (tax_rate_tax_rate_id) is wrong and would always resolve to null.
        return $this->belongsTo(TaxRate::class, 'tax_rate_id', 'tax_rate_id');
    }

    // Business Logic
    public function calculateAmount(): int|float
    {
        $this->amount = $this->quantity * $this->unit_price;

        if ($this->taxRate) {
            $this->tax_amount = $this->taxRate->calculateTax($this->amount);
        }

        return (float) $this->amount;
    }
}

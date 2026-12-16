<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sales Receipt Item Model
 *
 * Represents a line item on a sales receipt
 *
 * @property int $item_id
 * @property int $sales_receipt_id
 * @property int|null $account_id
 * @property string $description
 * @property int $quantity
 * @property float|string $unit_price
 * @property float|string $amount
 */
class SalesReceiptItem extends Model
{
    use HasFactory;

    #[\Override]
    protected $primaryKey = 'item_id';

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $fillable = [
        'sales_receipt_id',
        'account_id',
        'description',
        'quantity',
        'unit_price',
        'amount',
    ];

    #[\Override]
    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($item): void {
            // Existing line amounts describe the old quantity and price until recalculated.
            if (! isset($item->amount) || $item->amount == 0 || ($item->exists && $item->isDirty(['quantity', 'unit_price']))) {
                $item->amount = bcmul((string) $item->quantity, (string) $item->unit_price, 2);
            }
        });
    }

    /**
     * Get the sales receipt that owns this item
     */
    public function salesReceipt(): BelongsTo
    {
        return $this->belongsTo(SalesReceipt::class, 'sales_receipt_id', 'sales_receipt_id');
    }

    /**
     * Get the account for this item
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id', 'id');
    }
}

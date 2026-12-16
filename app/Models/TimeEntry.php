<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\IsTenantModel;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TimeEntry extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    protected $fillable = [
        'customer_id',
        'invoice_id',
        'start_time',
        'end_time',
        'description',
        'hourly_rate',
        'total_amount',
    ];

    #[\Override]
    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'hourly_rate' => 'decimal:2',
        'total_amount' => 'decimal:2',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    #[\Override]
    protected static function booted(): void
    {
        static::saving(function (self $entry): void {
            if (! $entry->exists || $entry->isDirty(['start_time', 'end_time', 'hourly_rate', 'total_amount'])) {
                $entry->calculateTotalAmount();
            }
        });
    }

    public function calculateTotalAmount(): float
    {
        // Unsaved drafts can omit fields even though persisted entries cannot.
        $attributes = $this->getAttributes();
        if (! isset($attributes['start_time'], $attributes['end_time'], $attributes['hourly_rate'])
            || $attributes['start_time'] === '' || $attributes['end_time'] === '' || $attributes['hourly_rate'] === '') {
            throw new DomainException('A time draft needs a valid ordered interval and a non-negative rate.');
        }

        $start = $this->start_time;
        $end = $this->end_time;
        $rate = $this->hourly_rate;
        if ($end->lt($start) || bccomp($rate, '0.00', 2) < 0) {
            throw new DomainException('A time draft needs a valid ordered interval and a non-negative rate.');
        }
        $seconds = $end->getTimestamp() - $start->getTimestamp();
        $this->total_amount = bcround(bcdiv(bcmul((string) $seconds, $rate, 2), '3600', 10), 2);

        return (float) $this->total_amount;
    }
}

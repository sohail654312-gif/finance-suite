<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\GeneratedJournalReview;
use App\Traits\IsTenantModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int|null $team_id
 * @property string|null $xero_id
 * @property string|null $sage_id
 * @property-read Invoice|null $invoice
 * @property-read Team|null $team
 */
class Payment extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    protected $primaryKey = 'payment_id';

    #[\Override]
    protected $fillable = [
        'invoice_id',
        'payment_date',
        'payment_amount',
        'qbo_id',
        'qbo_sync_token',
        'xero_id',
        'sage_id',
        'journal_entry_id',
        'team_id',
    ];

    protected $casts = [
        'payment_amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    public function hasLedgerEvidence(): bool
    {
        return $this->journal_entry_id !== null || JournalEntry::on($this->getConnectionName())
            ->where('team_id', $this->team_id)->where('generated_source', GeneratedJournalReview::sourceKey($this))->exists();
    }

    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function (): ?bool {
            $stored = $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName()))->lockForUpdate()->firstOrFail();
            if ($stored->hasLedgerEvidence()) {
                return false;
            }

            return parent::delete();
        });
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}

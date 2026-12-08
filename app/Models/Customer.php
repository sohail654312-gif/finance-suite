<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasNoStaffRoles;
use App\Traits\IsTenantModel;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property string|null $qbo_id
 * @property string|null $sage_id
 * @property string|null $xero_id
 * @property int|null $team_id
 * @property int $customer_id
 * @property string|null $password
 */
class Customer extends Authenticatable implements FilamentUser, HasName
{
    use HasFactory, Notifiable;
    use HasNoStaffRoles;
    use IsTenantModel;

    // protected $primaryKey = 'customer_id';
    protected $guard = 'customer';

    #[\Override]
    protected $casts = [
        'password' => 'hashed',
    ];

    /**
     * Customers may reach only their own portal — never the staff panels.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'customer';
    }

    public function getFilamentName(): string
    {
        return trim($this->customer_name.' '.($this->customer_last_name ?? ''));
    }

    #[\Override]
    protected $fillable = [
        'customer_name',
        'customer_last_name',
        'customer_address',
        'customer_email',
        'customer_phone',
        'customer_city',
        'credit_hold',
        'qbo_id',
        'sage_id',
        'xero_id',
        'team_id',
    ];

    #[\Override]
    protected $hidden = [
        'password',
        'remember_token',
    ];

    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function (): ?bool {
            $this->newQuery()->whereKey($this->getRawOriginal($this->getKeyName(), $this->getKey()))->lockForUpdate()->firstOrFail();
            if ($this->hasCreditApplicationHistory()) {
                throw new \DomainException('A customer with credit application history cannot be deleted.');
            }
            if ($this->hasPostedReceivableHistory()) {
                throw new \DomainException('A customer with posted receivable history cannot be deleted.');
            }

            return parent::delete();
        });
    }

    public function hasCreditApplicationHistory(): bool
    {
        $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
        $throughMemo = $this->getConnection()->table('credit_memo_applications as applications')
            ->join('credit_memos as memos', 'memos.credit_memo_id', '=', 'applications.credit_memo_id')
            ->where('memos.customer_id', $key)->exists();
        $throughInvoice = $this->getConnection()->table('credit_memo_applications as applications')
            ->join('invoices', 'invoices.id', '=', 'applications.invoice_id')->where('invoices.customer_id', $key)->exists();

        return $throughMemo || $throughInvoice;
    }

    public function hasPostedReceivableHistory(): bool
    {
        $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
        $postedInvoice = $this->getConnection()->table('invoices')->where('customer_id', $key)
            ->whereNotNull('journal_entry_id')->exists();
        $postedReceipt = $this->getConnection()->table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('invoices.customer_id', $key)->whereNotNull('payments.journal_entry_id')->exists();

        return $postedInvoice || $postedReceipt;
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'customer_id');
    }

    public function estimates()
    {
        return $this->hasMany(Estimate::class, 'customer_id');
    }

    public function creditMemos()
    {
        return $this->hasMany(CreditMemo::class, 'customer_id');
    }

    public function salesReceipts()
    {
        return $this->hasMany(SalesReceipt::class, 'customer_id');
    }

    public function delayedCharges()
    {
        return $this->hasMany(DelayedCharge::class, 'customer_id');
    }

    public function refundReceipts()
    {
        return $this->hasMany(RefundReceipt::class, 'customer_id');
    }

    public function isOverCreditLimit(): bool
    {
        return $this->credit_limit > 0 && $this->current_balance >= $this->credit_limit;
    }

    public function updateBalance(): void
    {
        $this->current_balance = $this->invoices()
            ->where('payment_status', 'pending')
            ->sum('total_amount');
        $this->save();
    }

    public function routeNotificationForMail(mixed $notification = null): ?string
    {
        return $this->customer_email;
    }

    public function routeNotificationForSms(mixed $notification = null): ?string
    {
        return $this->customer_phone;
    }
}

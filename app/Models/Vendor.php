<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\HasNoStaffRoles;
use App\Traits\IsTenantModel;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property string|null $password
 * @property string|null $qbo_id
 * @property string|null $sage_id
 * @property string|null $xero_id
 * @property int|null $team_id
 */
class Vendor extends Authenticatable implements FilamentUser
{
    use HasFactory;
    use HasNoStaffRoles;
    use IsTenantModel;
    use Notifiable;

    #[\Override]
    protected $primaryKey = 'vendor_id';

    /** Auth guard for the vendor portal. */
    protected string $guard = 'vendor';

    #[\Override]
    protected $fillable = [
        'name',
        'email',
        'phone',
        'address',
        'tax_id',
        'payment_terms',
        'status',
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
    protected $casts = [
        'password' => 'hashed',
    ];

    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function (): ?bool {
            $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
            $this->newQuery()->whereKey($key)->lockForUpdate()->firstOrFail();
            if ($this->hasCreditAllocationHistory() || $this->hasBillPaymentHistory() || $this->hasPostedBillHistory()) {
                throw new \DomainException('A vendor with financial settlement history cannot be deleted; mark it inactive instead.');
            }

            return parent::delete();
        });
    }

    public function hasCreditAllocationHistory(): bool
    {
        $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
        $hasAllocatedCredits = $this->getConnection()->table('vendor_credit_applications as applications')
            ->join('vendor_credits as credits', 'credits.vendor_credit_id', '=', 'applications.vendor_credit_id')
            ->where('credits.vendor_id', $key)->exists();
        $hasAllocatedBills = $this->getConnection()->table('vendor_credit_applications as applications')
            ->join('bills', 'bills.bill_id', '=', 'applications.bill_id')
            ->where('bills.vendor_id', $key)->exists();

        return $hasAllocatedCredits || $hasAllocatedBills;
    }

    public function hasBillPaymentHistory(): bool
    {
        $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());

        return $this->getConnection()->table('bill_payments as payments')
            ->join('bills', 'bills.bill_id', '=', 'payments.bill_id')
            ->where('bills.vendor_id', $key)->exists();
    }

    public function hasPostedBillHistory(): bool
    {
        return $this->getConnection()->table('bills')
            ->where('vendor_id', $this->getRawOriginal($this->getKeyName(), $this->getKey()))
            ->whereNotNull('journal_entry_id')->exists();
    }

    /**
     * Vendors may reach only their own portal — never the staff panels.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'vendor';
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'vendor_id', 'vendor_id');
    }

    public function bills()
    {
        return $this->hasMany(Bill::class, 'vendor_id', 'vendor_id');
    }

    public function vendorCredits()
    {
        return $this->hasMany(VendorCredit::class, 'vendor_id', 'vendor_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Approvable;
use App\Concerns\HasPayableLedgerPosting;
use App\Contracts\ApprovableRecord;
use App\Support\PersistedTeamAccess;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $payment_id
 * @property int $bill_id
 * @property int|null $bank_account_id
 * @property int|null $journal_entry_id
 * @property string $amount
 * @property int|null $requested_by
 * @property-read int|null $team_id
 * @property string $approval_status
 */
class BillPayment extends Model implements ApprovableRecord
{
    use Approvable;
    use HasFactory;
    use HasPayableLedgerPosting;

    #[\Override]
    protected $primaryKey = 'payment_id';

    #[\Override]
    protected $fillable = ['bill_id', 'payment_date', 'amount', 'payment_method', 'reference_number', 'bank_account_id', 'notes'];

    #[\Override]
    protected $casts = ['payment_date' => 'date', 'amount' => 'decimal:2', 'journal_entry_id' => 'integer', 'approved_at' => 'datetime'];

    public function getTeamIdAttribute(): ?int
    {
        $teamId = $this->bill()->withTrashed()->value('team_id');

        return $teamId === null ? null : (int) $teamId;
    }

    public function approvalAmount(): float
    {
        // Compatibility with Approvable; approval evidence uses the exact raw decimal.
        return (float) $this->amount;
    }

    protected function payableLedgerTeamId(): int
    {
        return (int) $this->bill()->withTrashed()->value('team_id');
    }

    protected function payableLedgerReference(): string
    {
        return 'bill-payment:'.$this->getKey();
    }

    protected function payableLedgerImmutableFields(): array
    {
        return ['bill_id', 'payment_date', 'amount', 'bank_account_id', 'payment_method', 'reference_number',
            'requested_by', 'approval_status', 'approved_by', 'approved_at', 'rejection_reason'];
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id', 'bill_id');
    }

    /** @return BelongsTo<BankConnection, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_account_id');
    }

    #[\Override]
    public function save(array $options = []): bool
    {
        return (bool) $this->changeSettlement(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return (bool) $this->changeSettlement(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    #[\Override]
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->changeSettlement(fn (): ?bool => parent::delete(), deleting: true);
    }

    private function changeSettlement(Closure $persist, bool $deleting = false): ?bool
    {
        $rawAmount = $deleting ? '0.00' : VendorCredit::canonicalAmount($this->getAttributes()['amount'] ?? null, positive: true);

        return $this->getConnection()->transaction(function () use ($persist, $deleting, $rawAmount): ?bool {
            if (array_key_exists('team_id', $this->getAttributes())) {
                throw new DomainException('Payment ownership is derived from its bill.');
            }
            $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
            $snapshot = $this->exists ? $this->newQuery()->whereKey($key)->firstOrFail() : null;
            $billId = $snapshot === null ? $this->bill_id : $snapshot->bill_id;
            $bill = (new Bill())->setConnection($this->getConnectionName())->newQuery()->withTrashed()
                ->whereKey($billId)->lockForUpdate()->first();
            if ($bill === null || $bill->trashed()) {
                throw new DomainException('Bill payments require an existing active bill.');
            }

            // All payment and credit writers serialize on the bill before child locks.
            $stored = $this->exists ? $this->newQuery()->whereKey($key)->lockForUpdate()->firstOrFail() : null;
            if ($deleting && $stored !== null && $stored->approvalRequest()->exists()) {
                throw new DomainException('A payment with review history cannot be deleted; use a controlled correction.');
            }
            $this->assertPayableLedgerHistory($deleting);
            if ($stored !== null && ($this->isDirty($this->getKeyName())
                || (string) $stored->bill_id !== (string) $billId
                || (string) $stored->bill_id !== (string) $this->getRawOriginal('bill_id')
                || ($this->isDirty('bill_id') && (string) $this->bill_id !== (string) $stored->bill_id))) {
                throw new DomainException('Bill payment identity and source bill cannot change; reload stale linkage.');
            }

            $vendor = (new Vendor())->setConnection($this->getConnectionName())->newQuery()
                ->whereKey($bill->vendor_id)->lockForUpdate()->first();
            if ($bill->team_id === null || (int) $bill->team_id < 1 || $vendor === null
                || (string) $vendor->team_id !== (string) $bill->team_id) {
                throw new DomainException('Bill payments require a vendor and bill from the same owned team.');
            }
            $this->authorizeActor((int) $bill->team_id);
            if ($stored === null) {
                if ($this->requested_by !== null && (string) $this->requested_by !== (string) auth()->id()) {
                    throw new DomainException('Payment maker must be the authenticated recorder.');
                }
                $this->requested_by = auth()->id();
            } elseif ($this->isDirty('requested_by')
                || (string) $this->getRawOriginal('requested_by') !== (string) $stored->requested_by) {
                throw new DomainException('The recorded payment maker is immutable.');
            }
            if (! in_array($bill->status, ['open', 'overdue', 'paid'], true)
                || ($stored === null && ($bill->status === 'paid' || $bill->payment_status === 'paid'))) {
                throw new DomainException('Bill payments require an open unpaid bill.');
            }

            $dirty = $this->getDirty();
            $amount = $stored !== null && ! array_key_exists('amount', $dirty)
                ? VendorCredit::canonicalAmount($stored->getRawOriginal('amount'), positive: true) : $rawAmount;
            $bankId = $stored !== null && ! array_key_exists('bank_account_id', $dirty) ? $stored->bank_account_id : $this->bank_account_id;
            if (! $deleting && $bankId !== null) {
                $bank = (new BankConnection())->setConnection($this->getConnectionName())->newQuery()
                    ->whereKey($bankId)->lockForUpdate()->first();
                if ($bank === null || (string) $bank->team_id !== (string) $bill->team_id || $bank->status !== 'active') {
                    throw new DomainException('Bill payments require an active bank connection from the bill team.');
                }
            }

            $cash = $this->sumCash((int) $billId);
            $headerCash = VendorCredit::canonicalAmount($bill->getRawOriginal('amount_paid') ?? '0.00');
            if (bccomp($cash, $headerCash, 2) !== 0) {
                throw new DomainException('Bill payment history does not match the persisted cash summary; reconcile before changing it.');
            }
            $credits = $this->sumCredits((int) $billId);
            $total = VendorCredit::canonicalAmount($bill->getRawOriginal('total_amount'), positive: true);
            $newCash = $stored === null ? $cash : bcsub($cash, VendorCredit::canonicalAmount($stored->getRawOriginal('amount'), positive: true), 2);
            if (! $deleting) {
                $newCash = bcadd($newCash, (string) $amount, 2);
            }
            $this->assertWithinBill($newCash, $credits, $total);

            if (! $deleting) {
                $this->bill_id = $billId;
                $this->amount = $amount;
                $this->bank_account_id = $bankId;
            }
            $saved = $persist();
            if ($saved) {
                $cash = $this->sumCash((int) $billId);
                $this->assertWithinBill($cash, $credits, $total);
                $settled = bcadd($cash, $credits, 2);
                $bill->amount_paid = $cash;
                $bill->payment_status = bccomp($settled, $total, 2) === 0 ? 'paid' : (bccomp($settled, '0', 2) > 0 ? 'partial' : 'unpaid');
                if ($bill->payment_status === 'paid') {
                    $bill->status = 'paid';
                } elseif ($bill->status === 'paid') {
                    $bill->status = 'open';
                }
                if (! $bill->save()) {
                    throw new DomainException('Bill payment summary could not be persisted.');
                }
            }

            return $saved;
        });
    }

    private function sumCash(int $billId): string
    {
        $cash = '0.00';
        foreach ($this->newQuery()->where('bill_id', $billId)->cursor() as $payment) {
            $cash = bcadd($cash, VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true), 2);
        }

        return $cash;
    }

    private function sumCredits(int $billId): string
    {
        $credits = '0.00';
        foreach ((new VendorCreditApplication())->setConnection($this->getConnectionName())->newQuery()->where('bill_id', $billId)->cursor() as $application) {
            $credits = bcadd($credits, VendorCredit::canonicalAmount($application->getRawOriginal('amount_applied'), positive: true), 2);
        }

        return $credits;
    }

    private function assertWithinBill(string $cash, string $credits, string $total): void
    {
        if (bccomp(bcadd($cash, $credits, 2), $total, 2) > 0) {
            throw new DomainException('Bill payment exceeds the remaining unpaid balance.');
        }
    }

    private function authorizeActor(int $teamId): void
    {
        if (! auth()->check() && request()->route() === null) {
            return;
        }
        $identity = auth()->user();
        $actor = $identity instanceof User ? (new User())->setConnection($this->getConnectionName())->newQuery()
            ->whereKey($identity->getKey())->lockForUpdate()->first() : null;
        $team = (new Team())->setConnection($this->getConnectionName())->newQuery()->whereKey($teamId)->where('status', 'active')->lockForUpdate()->first();
        if ($actor === null || $team === null || (int) $actor->current_team_id !== $teamId) {
            throw new DomainException('Bill payment changes require the persisted selected team.');
        }
        if ((int) $team->user_id !== (int) $actor->getKey()
            && PersistedTeamAccess::activeMemberships((int) $actor->getKey(), $this->getConnection())->where('team_id', $teamId)
                ->whereIn('role', ['admin', 'accountant'])->lockForUpdate()->first() === null) {
            throw new DomainException('Bill payment changes require a current accounting team role.');
        }
    }
}

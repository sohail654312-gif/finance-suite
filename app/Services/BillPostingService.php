<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Bill;
use App\Models\JournalEntry;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

class BillPostingService
{
    public function post(Bill $bill): JournalEntry
    {
        return $this->process($bill, review: false);
    }

    public function submitJournalForApproval(Bill $bill): JournalEntry
    {
        return $this->process($bill, review: true);
    }

    private function process(Bill $bill, bool $review): JournalEntry
    {
        $journal = DB::transaction(function () use ($bill, $review): JournalEntry {
            $source = Bill::query()->whereKey($bill->getRawOriginal($bill->getKeyName(), $bill->getKey()))->lockForUpdate()->firstOrFail();
            $teamId = (int) $source->team_id;
            abort_unless($teamId > 0 && PersistedTeamAccess::selectedTeamId(write: true) === $teamId, 403);
            $vendor = Vendor::query()->whereKey($source->vendor_id)->lockForUpdate()->first();
            if ($vendor === null || (int) $vendor->team_id !== $teamId) {
                throw new DomainException('Bill vendor must belong to the posting team.');
            }
            if ($source->journal_entry_id !== null) {
                if ($review) {
                    throw new DomainException('Bill is already posted.');
                }
                $entry = $source->journalEntry;
                if (! $entry instanceof JournalEntry || ! $entry->is_posted || (int) $entry->team_id !== $teamId
                    || $entry->reference_number !== 'bill:'.$source->getKey()) {
                    throw new DomainException('Bill linked to an invalid journal entry.');
                }

                return $entry;
            }
            if (! in_array($source->status, ['open', 'overdue', 'paid'], true)) {
                throw new DomainException('Only an open bill can be posted.');
            }
            $total = VendorCredit::canonicalAmount($source->getRawOriginal('total_amount'), positive: true);
            $cash = '0.00';
            foreach ($source->payments()->cursor() as $payment) {
                $cash = bcadd($cash, VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true), 2);
            }
            if (bccomp($cash, VendorCredit::canonicalAmount($source->getRawOriginal('amount_paid') ?? '0.00'), 2) !== 0
                || ($source->status === 'paid' && bccomp($cash, $total, 2) !== 0)) {
                throw new DomainException('Bill cash summary must agree with its actual settlement records before posting.');
            }
            $tax = VendorCredit::canonicalAmount($source->getRawOriginal('tax_amount') ?? '0.00');
            if (bccomp($tax, '0.00', 2) !== 0) {
                throw new DomainException('Taxed bills require an explicit input-tax posting treatment.');
            }
            $lines = $source->items()->orderBy('item_id')->get();
            $sum = '0.00';
            $debits = [];
            foreach ($lines as $line) {
                $amount = VendorCredit::canonicalAmount($line->getRawOriginal('amount'));
                $price = VendorCredit::canonicalAmount($line->getRawOriginal('unit_price'));
                $quantity = (string) $line->getRawOriginal('quantity');
                if (! preg_match('/^[1-9]\d{0,8}$/D', $quantity)
                    || bccomp(bcmul($quantity, $price, 2), $amount, 2) !== 0
                    || bccomp(VendorCredit::canonicalAmount($line->getRawOriginal('tax_amount') ?? '0.00'), '0.00', 2) !== 0) {
                    throw new DomainException('Bill lines must have exact consistent amounts and an explicit tax treatment.');
                }
                $account = Account::query()->whereKey($line->account_id)->first();
                if ($account === null || (int) $account->team_id !== $teamId || ! $account->is_active
                    || $account->account_type !== 'expense' || $account->normal_balance !== 'debit') {
                    throw new DomainException('Bill lines require an active expense account from the posting team.');
                }
                $sum = bcadd($sum, $amount, 2);
                if (bccomp($amount, '0.00', 2) > 0) {
                    $debits[] = ['account_id' => $account->getKey(), 'debit_amount' => $amount,
                        'credit_amount' => '0.00', 'description' => $line->description];
                }
            }
            if ($debits === [] || bccomp($sum, $total, 2) !== 0
                || bccomp($sum, VendorCredit::canonicalAmount($source->getRawOriginal('subtotal_amount')), 2) !== 0) {
                throw new DomainException('Bill totals must agree exactly with its persisted lines.');
            }
            $journalReview = app(GeneratedJournalReview::class);
            $draft = $journalReview->lockLatest($source);
            app(ApprovalService::class)->assertApproved($source);
            $payable = Account::query()->where('team_id', $teamId)->where('account_number', 2000)->first();
            if ($payable === null || ! $payable->is_active || $payable->account_type !== 'liability' || $payable->normal_balance !== 'credit') {
                throw new DomainException('An active accounts payable control account (2000) is required.');
            }
            $debits[] = ['account_id' => $payable->getKey(), 'debit_amount' => '0.00', 'credit_amount' => $total, 'description' => 'Accounts payable'];
            $entry = $journalReview->resolve($source, $draft, ['team_id' => $teamId, 'user_id' => $source->team?->user_id,
                'entry_date' => $source->bill_date->toDateString(), 'entry_type' => 'general',
                'reference_number' => 'bill:'.$source->getKey(), 'memo' => 'Bill '.$source->bill_number], $debits, $review);
            if ($review) {
                return $entry;
            }
            $source->recordLedgerPosting($entry);

            return $entry;
        });
        $bill->refresh();

        return $journal;
    }
}

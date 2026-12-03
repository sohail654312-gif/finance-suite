<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Models\VendorCredit;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

class BillPaymentPostingService
{
    public function post(BillPayment $payment): JournalEntry
    {
        $journal = DB::transaction(function () use ($payment): JournalEntry {
            $snapshot = BillPayment::query()->whereKey($payment->getRawOriginal($payment->getKeyName(), $payment->getKey()))->firstOrFail();
            $bill = Bill::query()->whereKey($snapshot->bill_id)->lockForUpdate()->firstOrFail();
            $source = BillPayment::query()->whereKey($snapshot->getKey())->lockForUpdate()->firstOrFail();
            $teamId = (int) $bill->team_id;
            abort_unless($teamId > 0 && PersistedTeamAccess::selectedTeamId(write: true) === $teamId, 403);
            if ((int) $source->bill_id !== (int) $bill->getKey()) {
                throw new DomainException('Bill payment source changed; reload before posting.');
            }
            if ($source->journal_entry_id !== null) {
                $entry = $source->journalEntry;
                if (! $entry instanceof JournalEntry || ! $entry->is_posted || (int) $entry->team_id !== $teamId
                    || $entry->reference_number !== 'bill-payment:'.$source->getKey()) {
                    throw new DomainException('Bill payment linked to an invalid journal entry.');
                }

                return $entry;
            }
            if ($bill->journal_entry_id === null || ! $bill->journalEntry?->is_posted
                || (int) $bill->journalEntry->team_id !== $teamId
                || $bill->journalEntry->reference_number !== 'bill:'.$bill->getKey()) {
                throw new DomainException('Post the source bill before posting its payment.');
            }
            if ($source->payment_date->lt($bill->bill_date)) {
                throw new DomainException('Bill payment posting date cannot precede the source bill.');
            }
            app(ApprovalService::class)->assertApproved($bill);
            $amount = VendorCredit::canonicalAmount($source->getRawOriginal('amount'), positive: true);
            if (ApprovalRule::matchFor('BillPayment', $amount, $teamId, lock: true) !== null) {
                throw new DomainException('This payment requires a supported independent payment approval workflow before posting.');
            }
            $cash = Account::query()->where('team_id', $teamId)->where('account_number', 1000)->first();
            $payable = Account::query()->where('team_id', $teamId)->where('account_number', 2000)->first();
            if ($cash === null || $payable === null || ! $cash->is_active || ! $payable->is_active
                || $cash->account_type !== 'asset' || $cash->normal_balance !== 'debit'
                || $payable->account_type !== 'liability' || $payable->normal_balance !== 'credit') {
                throw new DomainException('Active cash (1000) and accounts payable (2000) controls are required.');
            }
            $entry = new JournalEntry();
            $entry->forceFill(['team_id' => $teamId, 'user_id' => $bill->team?->user_id,
                'entry_date' => $source->payment_date, 'entry_type' => 'general', 'cash_flow_activity' => 'operating',
                'reference_number' => 'bill-payment:'.$source->getKey(), 'memo' => 'Bill payment '.$source->getKey()])->save();
            $entry->lines()->create(['account_id' => $payable->getKey(), 'debit_amount' => $amount, 'credit_amount' => '0.00', 'description' => 'Accounts payable']);
            $entry->lines()->create(['account_id' => $cash->getKey(), 'debit_amount' => '0.00', 'credit_amount' => $amount, 'description' => 'Cash']);
            $entry->post();
            $source->recordLedgerPosting($entry);

            return $entry;
        });
        $payment->refresh();

        return $journal;
    }
}

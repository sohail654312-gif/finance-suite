<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApprovalDeniedException;
use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

class BillPaymentPostingService
{
    /** @param array<string, mixed> $attributes */
    public function recordForReview(Bill $bill, array $attributes): BillPayment
    {
        return DB::transaction(function () use ($bill, $attributes): BillPayment {
            $source = Bill::query()->whereKey($bill->getRawOriginal($bill->getKeyName(), $bill->getKey()))->lockForUpdate()->firstOrFail();
            abort_unless(PersistedTeamAccess::canWriteRecord($source), 403);
            $this->assertPostedBill($source);
            Vendor::query()->whereKey($source->vendor_id)->lockForUpdate()->firstOrFail();
            app(ApprovalService::class)->assertApproved($source);
            $payment = $source->recordPayment($attributes);
            if ($payment->payment_date->lt($source->bill_date)) {
                throw new DomainException('Bill payment posting date cannot precede the source bill.');
            }
            $payment->submitForApproval();

            return $payment;
        });
    }

    public function post(BillPayment $payment): JournalEntry
    {
        return $this->process($payment, review: false);
    }

    public function submitJournalForApproval(BillPayment $payment): JournalEntry
    {
        return $this->process($payment, review: true);
    }

    private function process(BillPayment $payment, bool $review): JournalEntry
    {
        $journal = DB::transaction(function () use ($payment, $review): JournalEntry {
            $snapshot = BillPayment::query()->whereKey($payment->getRawOriginal($payment->getKeyName(), $payment->getKey()))->firstOrFail();
            $bill = Bill::query()->whereKey($snapshot->bill_id)->lockForUpdate()->firstOrFail();
            $source = BillPayment::query()->whereKey($snapshot->getKey())->lockForUpdate()->firstOrFail();
            $teamId = (int) $bill->team_id;
            abort_unless($teamId > 0 && PersistedTeamAccess::selectedTeamId(write: true) === $teamId, 403);
            if ((int) $source->bill_id !== (int) $bill->getKey()) {
                throw new DomainException('Bill payment source changed; reload before posting.');
            }
            if ($source->journal_entry_id !== null) {
                if ($review) {
                    throw new DomainException('Bill payment is already posted.');
                }
                $entry = $source->journalEntry;
                if (! $entry instanceof JournalEntry || ! $entry->is_posted || (int) $entry->team_id !== $teamId
                    || $entry->reference_number !== 'bill-payment:'.$source->getKey()) {
                    throw new DomainException('Bill payment linked to an invalid journal entry.');
                }

                return $entry;
            }
            $this->assertPostedBill($bill);
            if ($source->payment_date->lt($bill->bill_date)) {
                throw new DomainException('Bill payment posting date cannot precede the source bill.');
            }
            Vendor::query()->whereKey($bill->vendor_id)->lockForUpdate()->firstOrFail();
            $journalReview = app(GeneratedJournalReview::class);
            $draft = $journalReview->lockLatest($source);
            app(ApprovalService::class)->assertApproved($bill);
            $amount = VendorCredit::canonicalAmount($source->getRawOriginal('amount'), positive: true);
            app(ApprovalService::class)->assertApproved($source);
            if (ApprovalRule::matchFor('BillPayment', $amount, $teamId, lock: true) !== null) {
                $request = $source->approvalRequest()->firstOrFail();
                $reviewer = $request->steps()->where('status', 'approved')->orderByDesc('position')->value('decided_by');
                if ($source->approval_status !== 'approved' || (string) $source->getAttribute('approved_by') !== (string) $reviewer
                    || $source->getAttribute('approved_at') === null) {
                    throw new ApprovalDeniedException('Payment approval summary differs from its review evidence; resubmit for review.');
                }
            }
            $cash = Account::query()->where('team_id', $teamId)->where('account_number', 1000)->first();
            $payable = Account::query()->where('team_id', $teamId)->where('account_number', 2000)->first();
            if ($cash === null || $payable === null || ! $cash->is_active || ! $payable->is_active
                || $cash->account_type !== 'asset' || $cash->normal_balance !== 'debit'
                || $payable->account_type !== 'liability' || $payable->normal_balance !== 'credit') {
                throw new DomainException('Active cash (1000) and accounts payable (2000) controls are required.');
            }
            $entry = $journalReview->resolve($source, $draft, ['team_id' => $teamId, 'user_id' => $bill->team?->user_id,
                'entry_date' => $source->payment_date->toDateString(), 'entry_type' => 'general', 'cash_flow_activity' => 'operating',
                'reference_number' => 'bill-payment:'.$source->getKey(), 'memo' => 'Bill payment '.$source->getKey()], [
                ['account_id' => $payable->getKey(), 'debit_amount' => $amount, 'credit_amount' => '0.00', 'description' => 'Accounts payable'],
                ['account_id' => $cash->getKey(), 'debit_amount' => '0.00', 'credit_amount' => $amount, 'description' => 'Cash'],
            ], $review);
            if ($review) {
                return $entry;
            }
            $source->recordLedgerPosting($entry);

            return $entry;
        });
        $payment->refresh();

        return $journal;
    }

    private function assertPostedBill(Bill $bill): void
    {
        if ($bill->journal_entry_id === null || ! $bill->journalEntry?->is_posted
            || (int) $bill->journalEntry->team_id !== (int) $bill->team_id
            || $bill->journalEntry->reference_number !== 'bill:'.$bill->getKey()) {
            throw new DomainException('Post the source bill before posting its payment.');
        }
    }
}

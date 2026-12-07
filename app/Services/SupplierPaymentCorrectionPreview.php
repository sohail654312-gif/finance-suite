<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Models\VendorCredit;
use App\Models\VendorCreditApplication;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class SupplierPaymentCorrectionPreview
{
    /**
     * @return array{
     *     kind: 'preview', effective_date: string, period_status: string,
     *     amount: ?string, currency: ?string, recorder_evidence_present: bool,
     *     payment_journal: string, bill_journal: string,
     *     bill: array{status: string, payment_status: string, cash_payments: int,
     *         credit_applications: int, cash_allocated: ?string, outstanding: ?string},
     *     reason_codes: list<string>
     * }
     */
    public function inspect(int $paymentId, string $effectiveDate): array
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        Validator::make(['effective_date' => $effectiveDate], ['effective_date' => 'required|date_format:Y-m-d'])->validate();

        return DB::transaction(function () use ($paymentId, $effectiveDate, $teamId): array {
            $source = BillPayment::query()->whereKey($paymentId)
                ->whereHas('bill', fn ($query) => $query->where('team_id', $teamId))->firstOrFail();
            // Native cash and credit writers acquire the bill lock before changing allocations.
            $bill = Bill::query()->whereKey($source->bill_id)->where('team_id', $teamId)->sharedLock()->firstOrFail();
            $payment = BillPayment::query()->whereKey($paymentId)->where('bill_id', $bill->getKey())
                ->sharedLock()->firstOrFail();

            abort_unless(PersistedTeamAccess::selectedTeamId(write: true) === $teamId, 403);
            $team = Team::query()->findOrFail($teamId);

            $reasons = [];
            $recorder = $payment->requested_by !== null && User::query()->whereKey($payment->requested_by)->exists();
            if (! $recorder) {
                $reasons[] = 'recorder_evidence_missing';
            }
            $currency = app(ApprovalCandidateSnapshot::class)->currency($payment);
            if ($currency === null) {
                $reasons[] = 'transaction_currency_unrecorded';
            }
            try {
                $amount = VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true);
            } catch (DomainException) {
                $amount = null;
                $reasons[] = 'payment_amount_unverified';
            }

            $original = $payment->journalEntry()->where('team_id', $teamId)->first();
            $paymentJournal = $this->journalStatus($payment->journal_entry_id !== null, $original, 'bill-payment:'.$paymentId);
            if ($paymentJournal === 'verified' && $original instanceof JournalEntry
                && ($original->entry_date->ne($payment->payment_date)
                    || $amount === null || ! $this->matchesPaymentLines($original, $amount, $teamId))) {
                $paymentJournal = 'inconsistent';
            }
            if ($paymentJournal !== 'verified') {
                $reasons[] = 'payment_journal_'.$paymentJournal;
            }
            $billJournal = $this->journalStatus(
                $bill->journal_entry_id !== null,
                $bill->journalEntry()->where('team_id', $teamId)->first(),
                'bill:'.$bill->getKey(),
            );
            if ($billJournal !== 'verified') {
                $reasons[] = 'bill_journal_'.$billJournal;
            }
            if (! $bill->vendor()->where('team_id', $teamId)->exists()) {
                $reasons[] = 'bill_vendor_link_unverified';
            }

            $cutoff = $team->books_locked_before?->toDateString();
            $period = match (true) {
                $cutoff === null => 'cutoff_unconfigured',
                $effectiveDate < $cutoff => 'closed_by_native_cutoff',
                default => 'within_native_cutoff',
            };
            $reasons[] = $period === 'within_native_cutoff' ? 'open_period_unverified' : 'period_'.$period;
            if ($effectiveDate < $payment->payment_date->toDateString() || $payment->payment_date->lt($bill->bill_date)) {
                $reasons[] = 'payment_or_effective_date_inconsistent';
            }

            $allocations = $this->allocationEvidence($bill, $reasons);

            return [
                'kind' => 'preview',
                'effective_date' => $effectiveDate,
                'period_status' => $period,
                'amount' => $amount,
                'currency' => $currency,
                'recorder_evidence_present' => $recorder,
                'payment_journal' => $paymentJournal,
                'bill_journal' => $billJournal,
                'bill' => $allocations,
                'reason_codes' => $reasons,
            ];
        });
    }

    private function journalStatus(bool $hasLink, ?JournalEntry $journal, string $reference): string
    {
        if (! $hasLink) {
            return 'missing';
        }
        if ($journal === null || ! $journal->is_posted || $journal->posted_at === null
            || $journal->reference_number !== $reference) {
            return 'inconsistent';
        }

        return $journal->reversal()->exists() ? 'reversal_link_present' : 'verified';
    }

    private function matchesPaymentLines(JournalEntry $journal, string $amount, int $teamId): bool
    {
        $lines = $journal->lines()->with(['account' => fn ($query) => $query->where('team_id', $teamId)])->get();

        if ($lines->count() !== 2 || ! $journal->isBalanced()) {
            return false;
        }

        $expected = [
            1000 => ['asset', 'debit', '0.00', $amount],
            2000 => ['liability', 'credit', $amount, '0.00'],
        ];
        foreach ($lines as $line) {
            $account = $line->getRelation('account');
            if (! $account instanceof Account) {
                return false;
            }
            $number = (int) $account->account_number;
            if (($expected[$number] ?? null) !== [$account->account_type, $account->normal_balance, $line->debit_amount, $line->credit_amount]) {
                return false;
            }
            unset($expected[$number]);
        }

        return true;
    }

    /**
     * @param  list<string>  $reasons
     * @return array{status: string, payment_status: string, cash_payments: int, credit_applications: int,
     *     cash_allocated: ?string, outstanding: ?string}
     */
    private function allocationEvidence(Bill $bill, array &$reasons): array
    {
        $payments = $bill->payments()->get(['payment_id', 'amount', 'journal_entry_id']);
        $credits = VendorCreditApplication::query()->where('bill_id', $bill->getKey())->count();
        if (! in_array($bill->status, ['open', 'overdue', 'paid'], true)) {
            $reasons[] = 'bill_status_unsupported';
        }
        if ($payments->count() > 1) {
            $reasons[] = 'multiple_cash_payments_require_review';
        }
        if ($payments->contains(fn (BillPayment $payment): bool => $payment->journal_entry_id === null)) {
            $reasons[] = 'unposted_cash_allocations';
        }
        if ($credits > 0) {
            $reasons[] = 'credit_allocations_require_review';
        }

        $cash = $outstanding = null;
        try {
            $recordedCash = $payments->reduce(fn (string $total, BillPayment $payment): string => bcadd(
                $total, VendorCredit::canonicalAmount($payment->getRawOriginal('amount'), positive: true), 2,
            ), '0.00');
            $billCash = VendorCredit::canonicalAmount($bill->getRawOriginal('amount_paid'));
            $due = $bill->amount_due;
            if ($recordedCash !== $billCash || bccomp($due, '0.00', 2) < 0) {
                $reasons[] = 'settlement_totals_inconsistent';
            } else {
                $cash = $recordedCash;
                $outstanding = $due;
            }
        } catch (DomainException) {
            $reasons[] = 'settlement_amounts_unverified';
        }

        return [
            'status' => $bill->status,
            'payment_status' => $bill->payment_status,
            'cash_payments' => $payments->count(),
            'credit_applications' => $credits,
            'cash_allocated' => $cash,
            'outstanding' => $outstanding,
        ];
    }
}

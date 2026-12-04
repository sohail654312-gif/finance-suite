<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Support\PersistedTeamAccess;
use Illuminate\Support\Str;

/** Assemble review drafts under the source lock without linking or posting them. */
final class GeneratedJournalReview
{
    private ?JournalEntry $posting = null;

    public static function sourceKey(Invoice|Bill|Payment|BillPayment|JournalEntry $source): string
    {
        return class_basename($source).':'.$source->getKey();
    }

    public static function reversalSourceId(JournalEntry $draft): ?int
    {
        $source = $draft->generated_source;

        return $source !== null && preg_match('/^JournalEntry:([1-9][0-9]*)$/D', $source, $matches)
            ? (int) $matches[1]
            : null;
    }

    public function lockLatest(Invoice|Bill|Payment|BillPayment|JournalEntry $source): ?JournalEntry
    {
        $latest = JournalEntry::query()->where('generated_source', self::sourceKey($source))
            ->where('team_id', $source->getAttribute('team_id'))
            ->latest('id')->lockForUpdate()->first();

        return $latest !== null && ! $latest->is_posted ? $latest : null;
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function resolve(Invoice|Bill|Payment|BillPayment|JournalEntry $source, ?JournalEntry $draft, array $header, array $lines, bool $review): JournalEntry
    {
        $teamId = (int) $source->getAttribute('team_id');
        $amount = '0.00';
        foreach ($lines as $line) {
            $amount = bcadd($amount, ApprovalCandidateSnapshot::decimal($line['debit_amount']), 2);
        }
        $rule = ApprovalRule::matchFor('JournalEntry', $amount, $teamId);
        if ($review) {
            abort_unless(PersistedTeamAccess::canWriteRecord($source), 403);
            if ($rule === null) {
                throw new ApprovalDeniedException($source instanceof JournalEntry
                    ? 'No journal approval policy applies. Use Reverse.'
                    : 'No journal approval policy applies. Use Post to ledger.');
            }
        }
        if ($rule === null) {
            if ($source instanceof JournalEntry) {
                $header['reversal_of_id'] = $source->getKey();
            }

            return $this->create($header, $lines)->post();
        }

        if ($source instanceof JournalEntry) {
            $header['memo'] = sprintf(
                'Reversal of %s, dated %s. Original reference %s.',
                $source->entry_number,
                $source->entry_date->toDateString(),
                $source->reference_number ?? 'none',
            );
        }

        $fingerprint = app(ApprovalCandidateSnapshot::class)->fingerprint([
            'source' => self::sourceKey($source),
            'context' => $this->sourceFacts($source),
            'header' => array_diff_key($header, ['user_id' => true]),
            'lines' => array_map($this->lineFacts(...), $lines),
        ]);
        if ($draft !== null && $draft->getAttribute('generated_fingerprint') === $fingerprint
            && $this->matchesDraft($draft, $header, $lines)) {
            if ($review) {
                return $this->submit($draft);
            }

            $this->posting = $draft;
            try {
                return $draft->post($this);
            } finally {
                $this->posting = null;
            }
        }
        if (! $review) {
            throw new ApprovalDeniedException('Submit the current generated journal for review before posting.');
        }

        $entry = $this->create(array_replace($header, [
            'entry_number' => 'GEN-'.Str::ulid(),
            'generated_source' => self::sourceKey($source),
            'generated_fingerprint' => $fingerprint,
            'generated_originator' => $source->getRawOriginal($source instanceof JournalEntry ? 'user_id' : 'requested_by'),
            'generated_prepared_by' => auth()->id(),
        ]), $lines);

        return $this->submit($entry);
    }

    public function authorizesPosting(JournalEntry $entry): bool
    {
        return $this->posting === $entry;
    }

    private function submit(JournalEntry $entry): JournalEntry
    {
        if (self::reversalSourceId($entry) !== null && ! $entry->isBalanced()) {
            throw new ApprovalDeniedException('The proposed reversal must be balanced before review.');
        }

        $entry->submitForApproval();
        if ($entry->approvalRequest()->first()?->status !== 'pending') {
            throw new ApprovalDeniedException('The journal policy changed while submitting this draft. Refresh and try again.');
        }

        return $entry;
    }

    /** @param array<string, mixed> $header @param list<array<string, mixed>> $lines */
    private function create(array $header, array $lines): JournalEntry
    {
        $entry = new JournalEntry();
        $entry->forceFill($header)->save();
        $entry->lines()->createMany($lines);

        return $entry;
    }

    /** @param array<string, mixed> $header @param list<array<string, mixed>> $lines */
    private function matchesDraft(JournalEntry $draft, array $header, array $lines): bool
    {
        return $draft->entry_date->toDateString() === $header['entry_date']
            && $draft->entry_type === $header['entry_type']
            && $draft->reference_number === $header['reference_number']
            && $draft->memo === $header['memo']
            && $draft->cash_flow_activity === ($header['cash_flow_activity'] ?? null)
            && $draft->getRawOriginal('counterparty_team_id') === null
            && $draft->getRawOriginal('reversal_of_id') === null
            && $draft->lines()->orderBy('id')->get()->map(fn (JournalEntryLine $line): array => $this->lineFacts($line->getAttributes()))->all()
                === array_map($this->lineFacts(...), $lines);
    }

    /** @return array<string, string|null> */
    private function sourceFacts(Invoice|Bill|Payment|BillPayment|JournalEntry $source): array
    {
        $fields = match (true) {
            $source instanceof Invoice => ['customer_id', 'vendor_id', 'sales_order_id', 'due_date'],
            $source instanceof Bill => ['vendor_id', 'due_date'],
            $source instanceof Payment => ['invoice_id', 'payment_method', 'reference_number'],
            $source instanceof BillPayment => ['bill_id', 'payment_method', 'reference_number', 'bank_account_id', 'requested_by'],
            $source instanceof JournalEntry => ['team_id', 'user_id', 'entry_number', 'entry_date', 'entry_type',
                'reference_number', 'memo', 'posted_at', 'counterparty_team_id', 'reversal_of_id'],
        };

        $facts = [];
        foreach ($fields as $field) {
            $value = $source->getRawOriginal($field);
            $facts[$field] = $value === null ? null : (string) $value;
        }

        return $facts;
    }

    /** @param array<string, mixed> $line @return array<string, string|null> */
    private function lineFacts(array $line): array
    {
        return [
            'account_id' => (string) $line['account_id'],
            'debit_amount' => ApprovalCandidateSnapshot::decimal($line['debit_amount']),
            'credit_amount' => ApprovalCandidateSnapshot::decimal($line['credit_amount']),
            'description' => $line['description'] ?? null,
            'department' => $line['department'] ?? null,
            'cost_center' => $line['cost_center'] ?? null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\JournalEntry;
use DomainException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasPayableLedgerPosting
{
    private bool $attachingPayableJournal = false;

    /** @return list<string> */
    abstract protected function payableLedgerImmutableFields(): array;

    abstract protected function payableLedgerTeamId(): int;

    abstract protected function payableLedgerReference(): string;

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function recordLedgerPosting(JournalEntry $entry): void
    {
        if (! $this->exists || $this->isDirty()) {
            throw new DomainException('Ledger linkage requires an unchanged persisted payable source.');
        }
        $this->getConnection()->transaction(function () use ($entry): void {
            $source = $this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $journal = $entry->fresh();
            if ($source->journal_entry_id !== null || $journal === null || ! $journal->is_posted
                || (int) $journal->team_id !== $source->payableLedgerTeamId()
                || $journal->reference_number !== $source->payableLedgerReference()) {
                throw new DomainException('The payable requires its own posted journal from the same team.');
            }
            $this->attachingPayableJournal = true;
            try {
                $this->journal_entry_id = $journal->getKey();
                if (! $this->save()) {
                    throw new DomainException('The payable ledger link could not be persisted.');
                }
            } finally {
                $this->attachingPayableJournal = false;
            }
        });
    }

    protected function assertPayableLedgerHistory(bool $deleting = false): void
    {
        $source = $this->exists ? $this->newQueryWithoutScopes()
            ->whereKey($this->getRawOriginal($this->getKeyName(), $this->getKey()))->lockForUpdate()->firstOrFail() : null;
        if (! $this->attachingPayableJournal && $this->isDirty('journal_entry_id')) {
            throw new DomainException('Payable journal links are controlled by the posting service.');
        }
        if ($source === null || $source->journal_entry_id === null) {
            return;
        }
        if ($deleting || $this->isDirty($this->getKeyName())) {
            throw new DomainException('Posted payable history cannot be deleted or change identity.');
        }
        foreach ($this->payableLedgerImmutableFields() as $field) {
            if ($this->isDirty($field) || (string) $this->getOriginal($field) !== (string) $source->getAttribute($field)) {
                throw new DomainException('Posted payable financial facts are immutable; use a controlled correction.');
            }
        }
        if ($this->isDirty('deleted_at') && $this->getAttribute('deleted_at') !== null) {
            throw new DomainException('Posted payable history cannot be deleted.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Concerns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Shared recurrence engine for Invoice / Bill / Expense.
 *
 * A model with `is_recurring = true` is a TEMPLATE (config, not a billed
 * occurrence). `generateDue()` walks from `recurrence_start` forward one
 * frequency-step at a time, generating a draft child for every occurrence
 * date <= today that hasn't been generated yet (catch-up), bounded by
 * SAFETY_CAP per run. `last_generated` is advanced + persisted per
 * occurrence so a crash never re-generates an already-created child.
 *
 * Each using model MUST implement recurringDateColumns(); the other hooks
 * have safe defaults (no number column, no line items, no status resets).
 *
 * @mixin Model
 */
trait Recurring
{
    /** Max occurrences generated for one template in a single run. */
    protected int $recurringSafetyCap = 120;

    /**
     * Generate every occurrence due since last_generated. Returns the count
     * created this run. Idempotent: an immediate re-run generates 0.
     */
    public function generateDue(): int
    {
        if (! $this->exists) {
            return 0;
        }

        $today = today();
        $count = 0;

        while (true) {
            // A second worker may already have advanced this template. Use its
            // persisted cursor under the same lock as the child and line writes.
            [$capped, $generated] = $this->getConnection()->transaction(function () use ($today, $count): array {
                $template = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first();
                if ($template === null || ! $template->is_recurring || $template->recurrence_start === null
                    || ! in_array($template->recurrence_frequency, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
                    return [false, null];
                }

                $cursor = $template->last_generated
                    ? $template->nextRecurringDate($template->last_generated)
                    : $template->recurrence_start->copy();
                if ($cursor->gt($today) || ($template->recurrence_end !== null && $cursor->gt($template->recurrence_end))) {
                    return [false, null];
                }
                if ($count >= $this->recurringSafetyCap) {
                    return [true, null];
                }

                $template->makeRecurringOccurrence($cursor);
                $template->last_generated = $cursor->copy();
                if (! $template->save()) {
                    throw new RuntimeException('The recurring template cursor could not be saved.');
                }

                return [false, $cursor];
            });

            if ($generated === null) {
                if ($capped) {
                    Log::warning('Recurring safety cap hit; remaining occurrences resume next run.', [
                        'model' => static::class,
                        'id' => $this->getKey(),
                        'cap' => $this->recurringSafetyCap,
                    ]);
                }
                break;
            }
            $this->last_generated = $generated;
            $this->syncOriginalAttribute('last_generated');
            $count++;
        }

        return $count;
    }

    /**
     * Next occurrence date after $from. copy() avoids mutating the source
     * Carbon (date casts are mutable — this was the original bug).
     */
    protected function nextRecurringDate(Carbon $from): Carbon
    {
        return match ($this->recurrence_frequency) {
            'daily' => $from->copy()->addDay(),
            'weekly' => $from->copy()->addWeek(),
            'monthly' => $this->anchoredOccurrence($from->copy()->startOfMonth()->addMonth()),
            'yearly' => $this->anchoredOccurrence($from->copy()->startOfYear()->addYear()->month(($this->recurrence_start ?? $from)->month)),
            default => $from->copy(),
        };
    }

    private function anchoredOccurrence(Carbon $period): Carbon
    {
        // Clamp short months, but use the original anchor again in longer months.
        $day = $this->recurrence_start?->day ?? $period->day;

        return $period->day(min($day, $period->daysInMonth));
    }

    /**
     * Clone the template into one persisted draft occurrence dated $date.
     * team_id rides along via replicate(), so tenancy is preserved.
     */
    protected function makeRecurringOccurrence(Carbon $date): static
    {
        // A draft is a new source document, not a second identity for a
        // prior journal, provider document, or reminder delivery history.
        $child = $this->replicate([
            'journal_entry_id', 'qbo_id', 'qbo_sync_token', 'xero_id', 'sage_id',
            'reminders_sent', 'last_reminder_sent_at',
        ])->setConnection($this->getConnectionName());

        // A generated occurrence is not itself a template.
        $child->is_recurring = false;
        $child->recurrence_frequency = null;
        $child->recurrence_start = null;
        $child->recurrence_end = null;
        $child->last_generated = null;

        // Null the number column so the model's creating hook regenerates a
        // fresh unique one (copying it would violate uniqueness).
        $numberColumn = $this->recurringNumberColumn();
        if ($numberColumn !== null) {
            $child->{$numberColumn} = null;
        }

        foreach ($this->recurringDraftAttributes() as $key => $value) {
            $child->{$key} = $value;
        }

        foreach ($this->recurringDateColumns($date) as $key => $value) {
            $child->{$key} = $value;
        }

        if (! $child->save()) {
            throw new RuntimeException('The recurring draft could not be saved.');
        }

        // Clone line items (replicate copies attributes, not relations).
        $itemsRelation = $this->recurringItemsRelation();
        if ($itemsRelation !== null) {
            /** @var HasMany<Model, static> $relation */
            $relation = $this->{$itemsRelation}();
            $foreignKey = $relation->getForeignKeyName();

            /** @var iterable<Model> $items */
            $items = $this->{$itemsRelation};
            foreach ($items as $item) {
                $copy = $item->replicate()->setConnection($item->getConnectionName());
                $copy->{$foreignKey} = $child->getKey();
                if (! $copy->save()) {
                    throw new RuntimeException('A recurring draft line could not be saved.');
                }
            }
        }

        return $child;
    }

    /**
     * Column holding the document number to null out (regenerated by the
     * model's creating hook). Null = model has no number column (Expense).
     */
    protected function recurringNumberColumn(): ?string
    {
        return null;
    }

    /**
     * hasMany relation name for line items to clone. Null = single-row model
     * with no line items (Expense).
     */
    protected function recurringItemsRelation(): ?string
    {
        return null;
    }

    /**
     * Status/ownership resets applied to each generated draft.
     *
     * @return array<string, mixed>
     */
    protected function recurringDraftAttributes(): array
    {
        return [];
    }

    /**
     * Map the occurrence date onto this model's date column(s), e.g.
     * ['invoice_date' => $date, 'due_date' => $date->copy()->addDays(30)].
     *
     * @return array<string, mixed>
     */
    abstract protected function recurringDateColumns(Carbon $date): array;
}

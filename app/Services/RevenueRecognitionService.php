<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\RevenueSchedule;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class RevenueRecognitionService
{
    public function createFromInvoice(Invoice $invoice, int $periods, Account $deferred, Account $revenue): RevenueSchedule
    {
        if ($periods < 1) {
            throw new InvalidArgumentException('periods must be at least 1.');
        }
        if (RevenueSchedule::where('invoice_id', $invoice->getKey())->exists()) {
            throw new InvalidArgumentException('A revenue schedule already exists for this invoice.');
        }
        if ($deferred->is($revenue)) {
            throw new InvalidArgumentException('Deferred and revenue accounts must be different.');
        }
        if ($invoice->journal_entry_id !== null) {
            throw new InvalidArgumentException('Cannot create a revenue schedule for an invoice already posted to the ledger.');
        }

        $total = (float) $invoice->total_amount;
        $per = round($total / $periods, 2);
        $start = $invoice->invoice_date->copy();

        return DB::transaction(function () use ($invoice, $periods, $deferred, $revenue, $total, $per, $start): RevenueSchedule {
            $schedule = RevenueSchedule::create([
                'invoice_id' => $invoice->getKey(),
                'total_amount' => $total,
                'start_date' => $start,
                'periods' => $periods,
                'deferred_account_id' => $deferred->getKey(),
                'revenue_account_id' => $revenue->getKey(),
                'status' => 'active',
                'team_id' => $invoice->team_id,
            ]);

            if (! $schedule->exists) {
                throw new RuntimeException('The revenue schedule could not be recorded.');
            }

            for ($n = 1; $n <= $periods; $n++) {
                $amount = $n < $periods ? $per : round($total - $per * ($periods - 1), 2);
                $entry = $schedule->entries()->create([
                    'period_number' => $n,
                    'recognition_date' => $start->copy()->addMonths($n - 1),
                    'amount' => $amount,
                    'recognized' => false,
                ]);
                if (! $entry->exists) {
                    throw new RuntimeException('The revenue schedule period could not be recorded.');
                }
            }

            return $schedule;
        });
    }

    public function recognizeDue(RevenueSchedule $schedule): int
    {
        $persisted = $schedule->fresh(['invoice']);
        if ($persisted === null || $persisted->status !== 'active' || $persisted->invoice?->journal_entry_id === null) {
            return 0;
        }

        $today = today();
        $count = 0;
        $dueIds = $persisted->entries()->where('recognized', false)
            ->whereDate('recognition_date', '<=', $today)->orderBy('period_number')->pluck('id');

        foreach ($dueIds as $id) {
            $posted = DB::transaction(function () use ($persisted, $today, $id): bool {
                // Invoice reversal also locks the invoice before checking recognition history.
                $invoice = Invoice::query()->whereKey($persisted->invoice_id)->lockForUpdate()->first();
                $current = RevenueSchedule::query()->whereKey($persisted->getKey())->lockForUpdate()->first();
                if ($invoice === null || $invoice->journal_entry_id === null || $current === null || $current->status !== 'active'
                    || (string) $current->invoice_id !== (string) $invoice->getKey()
                    || (int) $invoice->team_id !== (int) $current->team_id) {
                    return false;
                }

                $entry = $current->entries()->whereKey($id)->lockForUpdate()->first();
                if ($entry === null || $entry->recognized || $entry->recognition_date->gt($today)) {
                    return false;
                }

                $journal = new JournalEntry();
                $journal->forceFill([
                    'entry_date' => $entry->recognition_date,
                    'entry_type' => 'general',
                    'reference_number' => (string) $current->getKey(),
                    'memo' => 'Revenue recognition — schedule #'.$current->getKey().' period '.$entry->period_number,
                    'team_id' => $current->team_id,
                    'user_id' => $current->team->user_id,
                ]);
                if (! $journal->save()) {
                    throw new RuntimeException('The recognition journal could not be recorded.');
                }

                $debit = $journal->lines()->create([
                    'account_id' => $current->deferred_account_id,
                    'debit_amount' => $entry->amount,
                    'credit_amount' => 0,
                    'description' => 'Deferred revenue recognised',
                ]);
                $credit = $journal->lines()->create([
                    'account_id' => $current->revenue_account_id,
                    'debit_amount' => 0,
                    'credit_amount' => $entry->amount,
                    'description' => 'Revenue recognised',
                ]);
                if (! $debit->exists || ! $credit->exists) {
                    throw new RuntimeException('The recognition journal lines could not be recorded.');
                }

                $journal->post();
                if (! $entry->update([
                    'recognized' => true,
                    'recognized_at' => now(),
                    'journal_entry_id' => $journal->getKey(),
                ])) {
                    throw new RuntimeException('The recognized revenue period could not be recorded.');
                }

                return true;
            });

            if ($posted) {
                $count++;
            }
        }

        DB::transaction(function () use ($persisted): void {
            $current = RevenueSchedule::query()->whereKey($persisted->getKey())->lockForUpdate()->first();
            if ($current !== null && $current->status === 'active'
                && ! $current->entries()->where('recognized', false)->exists()
                && ! $current->update(['status' => 'completed'])) {
                throw new RuntimeException('The completed schedule could not be recorded.');
            }
        });

        return $count;
    }
}

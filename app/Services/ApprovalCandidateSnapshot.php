<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApprovalDeniedException;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OutboundPayment;
use App\Models\PurchaseRequest;
use App\Models\RevenueSchedule;
use Illuminate\Database\Eloquent\Model;

/** Persisted financial facts only; approval and settlement flags are not evidence. */
final class ApprovalCandidateSnapshot
{
    public function amount(Model $source): string
    {
        if ($source instanceof JournalEntry) {
            $amount = '0.00';
            foreach ($source->lines()->orderBy('id')->get() as $line) {
                $amount = bcadd($amount, self::decimal($line->getRawOriginal('debit_amount')), 2);
            }

            return $amount;
        }

        $column = match (true) {
            $source instanceof Invoice, $source instanceof Bill, $source instanceof PurchaseRequest => 'total_amount',
            $source instanceof Expense, $source instanceof OutboundPayment, $source instanceof BillPayment => 'amount',
            default => throw new ApprovalDeniedException('This source does not support native approval evidence.'),
        };

        return self::decimal($source->getRawOriginal($column));
    }

    public static function decimal(mixed $amount): string
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || ! preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D', (string) $amount)) {
            throw new ApprovalDeniedException('Approval amounts must be exact non-negative decimals.');
        }

        return bcadd((string) $amount, '0.00', 2);
    }

    public function currency(Model $source): ?string
    {
        if (! $source instanceof OutboundPayment) {
            // Host invoices, bills and journals have no ISO currency column.
            return null;
        }
        $currency = $source->getRawOriginal('currency');
        if (! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new ApprovalDeniedException('The payment requires its persisted ISO currency.');
        }

        return $currency;
    }

    /** @return array<string, mixed> */
    public function capture(Model $source, ApprovalRule $rule): array
    {
        $fields = match (true) {
            $source instanceof Invoice => ['customer_id', 'vendor_id', 'sales_order_id', 'invoice_date', 'due_date', 'total_amount'],
            $source instanceof Bill => ['vendor_id', 'bill_date', 'due_date', 'subtotal_amount', 'tax_amount', 'tax_rate_id', 'total_amount'],
            $source instanceof BillPayment => ['requested_by', 'bill_id', 'payment_date', 'amount', 'payment_method', 'reference_number', 'bank_account_id'],
            $source instanceof Expense => ['amount', 'date', 'user_id', 'project_id', 'is_indirect', 'allocation_percentage'],
            $source instanceof PurchaseRequest => ['supplier_id', 'request_date', 'total_amount'],
            $source instanceof JournalEntry => ['entry_date', 'entry_type', 'counterparty_team_id', 'reference_number', 'cash_flow_activity'],
            $source instanceof OutboundPayment => ['requested_by', 'bank_connection_id', 'account_id', 'amount', 'currency', 'reference', 'idempotency_key'],
            default => throw new ApprovalDeniedException('This source does not support native approval evidence.'),
        };
        $snapshot = [
            'version' => 1,
            'source_type' => $source->getMorphClass(),
            'source_id' => (string) $source->getKey(),
            'team_id' => (int) $source->getAttribute('team_id'),
            'amount' => $this->amount($source),
            'currency' => $this->currency($source),
            'fields' => $this->fields($source, $fields),
            'policy' => [
                'id' => (string) $rule->getKey(),
                'team_id' => (int) $rule->getAttribute('team_id'),
                'type' => $rule->getAttribute('approvable_type'),
                'minimum_amount' => self::decimal($rule->getRawOriginal('min_amount')),
                'steps' => $this->roles($rule),
                'fallback_role' => $rule->getAttribute('fallback_role'),
            ],
        ];
        if ($source instanceof BillPayment) {
            $bill = $source->bill()->withTrashed()->lockForUpdate()->firstOrFail();
            $journal = $bill->journalEntry;
            if ($source->requested_by === null || $source->journal_entry_id !== null || $bill->trashed()
                || $journal === null || ! $journal->is_posted || (int) $journal->team_id !== (int) $bill->team_id
                || $journal->reference_number !== 'bill:'.$bill->getKey() || $source->payment_date->lt($bill->bill_date)
                || bccomp($snapshot['amount'], '0.00', 2) <= 0) {
                throw new ApprovalDeniedException('Payment review requires a known recorder, an unposted payment and its own posted bill.');
            }
            $snapshot['bill_source'] = $this->fields($bill, ['bill_id', 'team_id', 'vendor_id', 'bill_date', 'subtotal_amount', 'tax_amount', 'tax_rate_id', 'total_amount', 'journal_entry_id']);
        }
        if ($source instanceof Invoice || $source instanceof Bill || $source instanceof PurchaseRequest) {
            $relation = $source->items();
            $model = $relation->getRelated();
            $columns = $source instanceof PurchaseRequest
                ? ['description', 'quantity', 'unit_price', 'total_price']
                : ['account_id', 'description', 'quantity', 'unit_price', 'amount', 'tax_amount', 'tax_rate_id'];
            $snapshot['items'] = $relation->orderBy($model->getKeyName())->lockForUpdate()->get()
                ->map(fn (Model $item): array => ['id' => (string) $item->getKey(), 'fields' => $this->fields($item, $columns)])->all();
        }
        if ($source instanceof Invoice) {
            $snapshot['revenue_schedules'] = RevenueSchedule::query()->where('invoice_id', $source->getKey())
                ->orderBy('id')->lockForUpdate()->get()
                ->map(fn (Model $schedule): array => $this->fields($schedule, ['id', 'team_id', 'total_amount', 'deferred_account_id', 'revenue_account_id', 'start_date', 'periods']))->all();
        }
        if ($source instanceof JournalEntry) {
            $columns = ['account_id', 'debit_amount', 'credit_amount', 'description'];
            if ($source->generated_source !== null) {
                $columns = [...$columns, 'department', 'cost_center'];
                $snapshot['generated'] = $this->fields($source, ['generated_source', 'generated_fingerprint', 'generated_originator', 'generated_prepared_by', 'memo']);
            }
            $snapshot['lines'] = $source->lines()->orderBy('id')->get()
                ->map(fn (Model $line): array => ['id' => (string) $line->getKey(), 'fields' => $this->fields($line, $columns)])->all();
        }
        if ($source instanceof OutboundPayment) {
            // Recipient details are needed for binding, not for approval-list display.
            $snapshot['recipient_fingerprint'] = hash('sha256', json_encode($this->canonical($source->getAttribute('receiver')), JSON_THROW_ON_ERROR));
        }

        return $snapshot;
    }

    /** @return list<string> */
    public function roles(ApprovalRule $rule): array
    {
        $steps = $rule->getAttribute('steps');
        if (! is_array($steps) || $steps === [] || ! array_is_list($steps)
            || collect($steps)->contains(fn ($role): bool => ! is_string($role) || trim($role) === '')) {
            throw new ApprovalDeniedException('The approval policy requires ordered reviewer roles.');
        }

        return $steps;
    }

    public function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonical($snapshot), JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $fields @return array<string, mixed> */
    private function fields(Model $model, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $model->getRawOriginal($field);
            $values[$field] = $value === null ? null : (string) $value;
        }

        return $values;
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => $this->canonical($item), $value);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

class SalesOrderService
{
    public function createFromEstimate(Estimate $estimate): SalesOrder
    {
        return DB::transaction(function () use ($estimate): SalesOrder {
            $estimate = Estimate::query()->whereKey($estimate->getKey())->lockForUpdate()->firstOrFail();
            if ($estimate->status !== 'accepted') {
                throw new \DomainException('Only an accepted estimate can become a sales order.');
            }
            if ($estimate->salesOrder()->exists()) {
                throw new \DomainException('This estimate already has a sales order.');
            }
            if ($estimate->invoice_id !== null) {
                throw new \DomainException('This estimate has already been invoiced directly.');
            }

            $order = SalesOrder::create([
                'customer_id' => $estimate->customer_id,
                'estimate_id' => $estimate->estimate_id,
                'order_date' => today(),
                'status' => 'confirmed',
                'subtotal_amount' => $estimate->subtotal_amount,
                'tax_amount' => $estimate->tax_amount,
                'total_amount' => $estimate->total_amount,
            ]);

            if (! $order->exists) {
                throw new \DomainException('The sales order could not be saved.');
            }

            foreach ($estimate->items as $item) {
                $line = $order->items()->create([
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'amount' => $item->amount,
                    'tax_amount' => $item->tax_amount,
                    'tax_rate_id' => $item->tax_rate_id,
                ]);
                if (! $line->exists) {
                    throw new \DomainException('A sales order line could not be saved.');
                }
            }

            return $order;
        });
    }

    public function convertToInvoice(SalesOrder $order): Invoice
    {
        return DB::transaction(function () use ($order): Invoice {
            $order = SalesOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (in_array($order->status, ['invoiced', 'cancelled'], true)) {
                throw new \DomainException('This sales order cannot be invoiced.');
            }
            if ($order->invoice()->exists()) {
                throw new \DomainException('This sales order already has an invoice.');
            }

            $invoice = Invoice::create([
                'customer_id' => $order->customer_id,
                'sales_order_id' => $order->id,
                // Invoice has no team-stamping hook (unlike SalesOrder); pass it
                // explicitly or the row falls back to the team_id=1 column default.
                'team_id' => $order->team_id,
                'invoice_date' => today(),
                'due_date' => today()->addDays(30),
                // App convention: invoices.total_amount is the PRE-TAX subtotal; line
                // tax lives per-item (getTotalWithTax() sums it). Seeding the SO's
                // tax-inclusive total would be clobbered by InvoiceItem's saved hook
                // (calculateTotals = sum of line amounts) — so seed the subtotal.
                'total_amount' => $order->subtotal_amount,
                'payment_status' => 'pending',
            ]);

            if (! $invoice->exists) {
                throw new \DomainException('The sales order invoice draft could not be saved.');
            }

            foreach ($order->items as $item) {
                $line = $invoice->items()->create([
                    // account_id rides along from the estimate; estimates carry none,
                    // so it is null and must be assigned before GL posting (see the
                    // pre-existing estimate->invoice path — same limitation).
                    'account_id' => $item->account_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'amount' => $item->amount,
                    'tax_amount' => $item->tax_amount,
                    'tax_rate_id' => $item->tax_rate_id,
                ]);
                if (! $line->exists) {
                    throw new \DomainException('A sales order invoice line could not be saved.');
                }
            }

            if (! $order->update(['status' => 'invoiced'])) {
                throw new \DomainException('The sales order invoice status could not be saved.');
            }

            // The item saved-hook recomputed total_amount on a freshly-queried
            // instance; refresh so the returned object matches the persisted row.
            return $invoice->refresh();
        });
    }
}

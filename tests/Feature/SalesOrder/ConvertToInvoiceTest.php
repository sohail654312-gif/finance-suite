<?php

// src/tests/Feature/SalesOrder/ConvertToInvoiceTest.php
declare(strict_types=1);

namespace Tests\Feature\SalesOrder;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\Team;
use App\Models\User;
use App\Services\SalesOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConvertToInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function confirmedOrder(): SalesOrder
    {
        $customer = Customer::factory()->create();
        $order = SalesOrder::create([
            'customer_id' => $customer->id, 'order_date' => '2026-07-01',
            'status' => 'confirmed', 'subtotal_amount' => 100, 'tax_amount' => 0, 'total_amount' => 100,
        ]);
        $order->items()->create([
            'description' => 'Widget', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_amount' => 0,
        ]);

        return $order;
    }

    public function test_converts_to_invoice_and_marks_order_invoiced(): void
    {
        $order = $this->confirmedOrder();
        $invoice = app(SalesOrderService::class)->convertToInvoice($order);

        $this->assertSame($order->id, $invoice->sales_order_id);
        $this->assertSame($order->customer_id, $invoice->customer_id);
        $this->assertSame('100.00', (string) $invoice->total_amount);
        $this->assertNotEmpty($invoice->invoice_number);
        $this->assertCount(1, $invoice->items);
        $this->assertSame('invoiced', $order->fresh()->status);
    }

    public function test_cannot_invoice_twice(): void
    {
        $order = $this->confirmedOrder();
        app(SalesOrderService::class)->convertToInvoice($order);

        $this->expectException(\DomainException::class);
        app(SalesOrderService::class)->convertToInvoice($order->fresh());
    }

    public function test_preexisting_draft_invoice_blocks_a_second_conversion_after_a_status_mismatch(): void
    {
        $order = $this->confirmedOrder();
        $existing = Invoice::factory()->create([
            'sales_order_id' => $order->getKey(), 'customer_id' => $order->customer_id,
            'total_amount' => '100.00', 'payment_status' => 'pending',
        ])->refresh();
        $before = $existing->getRawOriginal();

        try {
            app(SalesOrderService::class)->convertToInvoice($order);
            $this->fail('The service created a duplicate for an already linked order.');
        } catch (\DomainException $error) {
            $this->assertSame('This sales order already has an invoice.', $error->getMessage());
        }

        $this->assertSame(1, Invoice::where('sales_order_id', $order->getKey())->count());
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_cannot_invoice_a_cancelled_order(): void
    {
        $order = $this->confirmedOrder();
        $cached = $order->fresh();
        $order->cancel();

        try {
            app(SalesOrderService::class)->convertToInvoice($cached);
            $this->fail('The cancelled sales order was invoiced.');
        } catch (\DomainException $error) {
            $this->assertSame('This sales order cannot be invoiced.', $error->getMessage());
        }
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, Invoice::where('sales_order_id', $order->id)->count());
    }

    public function test_invoice_and_lines_roll_back_if_order_status_cannot_be_saved(): void
    {
        $order = $this->confirmedOrder();
        $events = SalesOrder::getEventDispatcher();
        SalesOrder::setEventDispatcher(clone $events);

        try {
            SalesOrder::updating(fn (SalesOrder $stored): ?bool => $stored->status === 'invoiced' ? false : null);
            try {
                app(SalesOrderService::class)->convertToInvoice($order);
                $this->fail('Conversion reported success after the status save failed.');
            } catch (\DomainException $error) {
                $this->assertSame('The sales order invoice status could not be saved.', $error->getMessage());
            }
            $this->assertSame('confirmed', $order->fresh()->status);
            $this->assertSame(0, Invoice::where('sales_order_id', $order->id)->count());
            $this->assertDatabaseCount('invoice_items', 0);
        } finally {
            SalesOrder::setEventDispatcher($events);
        }
    }

    public function test_invoice_total_is_pre_tax_and_carries_the_orders_team(): void
    {
        $user = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $user->id, 'name' => 'Acme', 'personal_team' => false]);
        $customer = Customer::factory()->create();

        $order = SalesOrder::create([
            'customer_id' => $customer->id, 'order_date' => '2026-07-01', 'team_id' => $team->id,
            'status' => 'confirmed', 'subtotal_amount' => 200, 'tax_amount' => 20, 'total_amount' => 220,
        ]);
        $order->items()->create([
            'description' => 'x', 'quantity' => 1, 'unit_price' => 200, 'amount' => 200, 'tax_amount' => 20,
        ]);

        $invoice = app(SalesOrderService::class)->convertToInvoice($order);

        // App convention: invoices.total_amount is PRE-TAX; line tax is added by getTotalWithTax().
        $this->assertSame('200.00', (string) $invoice->total_amount);
        $this->assertSame(220.0, $invoice->getTotalWithTax());
        // Converted invoice must carry the order's team, not the DB default (team 1).
        $this->assertSame($team->id, (int) $invoice->team_id);
    }
}

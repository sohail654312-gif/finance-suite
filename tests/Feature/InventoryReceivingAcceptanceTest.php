<?php

declare(strict_types=1);

use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Sanctum\Sanctum;
use Liberu\Accounting\InventoryAccounting\Actions\CreateInventoryItem;
use Liberu\Accounting\InventoryAccounting\Actions\IssueInventory;
use Liberu\Accounting\InventoryAccounting\Actions\ReceiveInventory;
use Liberu\Accounting\InventoryAccounting\Exceptions\InvalidInventory;
use Liberu\Accounting\InventoryAccounting\Queries\InventoryQuery;
use Liberu\Accounting\PurchaseOrders\Actions\RecordPurchaseReceipt;
use Liberu\Accounting\PurchaseOrders\Enums\PurchaseOrderStatus;
use Liberu\Accounting\PurchaseOrders\Exceptions\InvalidPurchaseOrder;
use Liberu\Accounting\PurchaseOrders\Models\PurchaseOrder;

it('keeps partial order receipts and FIFO stock movements tied to the same source facts', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    Sanctum::actingAs($owner->fresh(), ['accounting.purchase-orders.read', 'accounting.purchase-orders.write']);
    $orders = '/api/v1/accounting/purchase-orders';
    $this->postJson($orders, [
        'supplier_ref' => 'synthetic-supplier', 'currency' => 'PKR', 'lines' => [
            ['item_ref' => 'synthetic-bearings', 'quantity' => 5, 'unit_price' => '7.23'],
            ['item_ref' => 'synthetic-bolts', 'quantity' => 2, 'unit_price' => '1.07'],
        ],
    ])->assertCreated()->assertJsonPath('data.status', 'draft');
    $order = PurchaseOrder::query()->where('team_id', $team->getKey())->sole();
    $orderPath = $orders.'/'.$order->getKey();
    $bearingLine = $order->lines->sole('item_ref', 'synthetic-bearings');
    $boltLine = $order->lines->sole('item_ref', 'synthetic-bolts');
    $item = app(CreateInventoryItem::class)->handle([
        'team_id' => $team->getKey(), 'item_ref' => $bearingLine->item_ref, 'description' => 'Synthetic bearings',
        'warehouse_ref' => 'LOCAL', 'currency' => 'PKR', 'valuation_method' => 'fifo',
    ]);
    $receiving = app(RecordPurchaseReceipt::class);
    $stock = app(ReceiveInventory::class);
    $issuance = app(IssueInventory::class);

    $first = ['receipt_ref' => 'synthetic-grn-1', 'received_on' => '2026-12-01', 'lines' => [
        ['line_id' => $bearingLine->getKey(), 'quantity' => 2],
    ]];
    expect(fn () => $receiving->handle($order, $first))->toThrow(InvalidPurchaseOrder::class, 'Only issued orders can receive goods.');
    expect($bearingLine->fresh()->received_quantity)->toBe('0.0000')->and($order->receipts()->count())->toBe(0);
    $this->postJson($orderPath.'/transition', ['status' => 'pending_approval'])->assertOk()->assertJsonPath('data.status', 'pending_approval');
    $this->postJson($orderPath.'/transition', ['status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson($orderPath.'/transition', ['status' => 'issued', 'commitment_ref' => 'synthetic-commitment'])
        ->assertOk()->assertJsonPath('data.status', 'issued');

    $this->postJson($orderPath.'/receipts', $first)->assertCreated()->assertJsonPath('receipt_ref', 'synthetic-grn-1');
    $receipt = $order->receipts()->sole();
    expect($order->refresh()->status)->toBe(PurchaseOrderStatus::PartiallyReceived)
        ->and($bearingLine->fresh()->received_quantity)->toBe('2.0000')
        ->and($item->fresh()->quantity_on_hand)->toBe('0.0000');
    expect(fn () => $receiving->handle($order->refresh(), $first))->toThrow(UniqueConstraintViolationException::class);
    expect($order->receipts()->count())->toBe(1)->and($bearingLine->fresh()->received_quantity)->toBe('2.0000');

    $firstMovement = [
        'movement_ref' => 'synthetic-receive-1', 'quantity' => $receipt->lines[0]['quantity'],
        'unit_cost' => $bearingLine->unit_price, 'source_ref' => $receipt->receipt_ref,
        'occurred_at' => $receipt->received_on,
    ];
    $layer = $stock->handle($item, $firstMovement);
    expect(fn () => $stock->handle($item->refresh(), $firstMovement))->toThrow(UniqueConstraintViolationException::class);
    expect($item->fresh()->quantity_on_hand)->toBe('2.0000')->and($item->fresh()->inventory_value)->toBe('14.46')
        ->and($item->layers()->count())->toBe(1)->and($layer->source_ref)->toBe($receipt->receipt_ref);

    $second = ['receipt_ref' => 'synthetic-grn-2', 'received_on' => '2026-12-02', 'lines' => [
        ['line_id' => $bearingLine->getKey(), 'quantity' => 3],
        ['line_id' => $boltLine->getKey(), 'quantity' => 2],
    ]];
    $excessive = $second;
    $excessive['lines'][1]['quantity'] = 3;
    expect(fn () => $receiving->handle($order->refresh(), $excessive))->toThrow(InvalidPurchaseOrder::class, 'Receipt exceeds remaining ordered quantity.');
    expect($order->receipts()->count())->toBe(1)->and($order->fresh()->status)->toBe(PurchaseOrderStatus::PartiallyReceived)
        ->and($bearingLine->fresh()->received_quantity)->toBe('2.0000')
        ->and($boltLine->fresh()->received_quantity)->toBe('0.0000');

    $this->postJson($orderPath.'/receipts', $second)->assertCreated()->assertJsonPath('receipt_ref', 'synthetic-grn-2');
    $this->getJson($orderPath)->assertOk()->assertJsonPath('data.status', 'received')->assertJsonCount(2, 'data.receipts');
    $lastReceipt = $order->receipts()->where('receipt_ref', 'synthetic-grn-2')->sole();
    $secondLayer = $stock->handle($item->refresh(), [
        'movement_ref' => 'synthetic-receive-2', 'quantity' => $lastReceipt->lines[0]['quantity'],
        'unit_cost' => $bearingLine->unit_price, 'source_ref' => $lastReceipt->receipt_ref,
        'occurred_at' => $lastReceipt->received_on,
    ]);
    expect($order->refresh()->status)->toBe(PurchaseOrderStatus::Received)
        ->and($boltLine->fresh()->received_quantity)->toBe('2.0000')
        ->and($item->fresh()->quantity_on_hand)->toBe($bearingLine->fresh()->received_quantity)
        ->and($item->fresh()->inventory_value)->toBe('36.15');

    $issue = ['movement_ref' => 'synthetic-issue', 'quantity' => 3, 'source_ref' => 'synthetic-sale', 'occurred_at' => '2026-12-03'];
    expect($issuance->handle($item->refresh(), $issue))->toBe(21.69);
    $afterIssue = $item->fresh()->getRawOriginal();
    expect(fn () => $issuance->handle($item->refresh(), array_replace($issue, ['movement_ref' => 'synthetic-excessive'])))
        ->toThrow(InvalidInventory::class, 'Insufficient quantity on hand.');
    expect($item->fresh()->getRawOriginal())->toBe($afterIssue)
        ->and($item->movements()->orderBy('id')->pluck('source_ref')->all())->toBe([
            $receipt->receipt_ref, $lastReceipt->receipt_ref, 'synthetic-sale',
        ])
        ->and($layer->fresh()->quantity_remaining)->toBe('0.0000')
        ->and($secondLayer->fresh()->quantity_remaining)->toBe('2.0000')
        ->and(app(InventoryQuery::class)->valuation($item->refresh()))->toMatchArray(['quantity_on_hand' => 2.0, 'inventory_value' => 14.46])
        ->and(JournalEntry::count())->toBe(0);
});

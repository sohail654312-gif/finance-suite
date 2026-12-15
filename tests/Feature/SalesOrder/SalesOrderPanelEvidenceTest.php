<?php

declare(strict_types=1);

use App\Filament\App\Resources\SalesOrders\Pages\ListSalesOrders;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->salesTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->salesTeam, isQuiet: true);
    $customer = Customer::factory()->create(['team_id' => $this->salesTeam->id]);
    $this->salesOrder = SalesOrder::create([
        'customer_id' => $customer->id, 'team_id' => $this->salesTeam->id, 'order_date' => '2026-12-10',
        'status' => 'confirmed', 'subtotal_amount' => '75.25', 'tax_amount' => '0.00', 'total_amount' => '75.25',
    ]);
    $this->salesOrder->items()->create(['description' => 'Synthetic panel order',
        'quantity' => 1, 'unit_price' => '75.25', 'amount' => '75.25', 'tax_amount' => '0.00']);
});

it('converts the visible order to exactly one owned invoice draft without posting it', function (): void {
    $action = TestAction::make('convertToInvoice')->table($this->salesOrder);
    Livewire::test(ListSalesOrders::class)
        ->assertCanSeeTableRecords([$this->salesOrder])
        ->assertActionVisible($action)->callAction($action)->assertNotified('Invoice created');
    expect(Invoice::sole()->sales_order_id)->toBe($this->salesOrder->id)
        ->and(Invoice::sole()->team_id)->toBe($this->salesTeam->id)
        ->and(Invoice::sole()->total_amount)->toBe('75.25')
        ->and(Invoice::sole()->journal_entry_id)->toBeNull()
        ->and($this->salesOrder->fresh()->status)->toBe('invoiced')
        ->and(JournalEntry::count())->toBe(0);
    Livewire::test(ListSalesOrders::class)->assertActionHidden($action);
    Http::assertNothingSent();
});

it('shows the panel failure accurately and rolls invoice and lines back when conversion is refused', function (string $failure, string $notice): void {
    if ($failure === 'order status') {
        $id = $this->salesOrder->id;
        Event::listen('eloquent.updating: '.SalesOrder::class, static fn (SalesOrder $order): ?bool => $order->id === $id && $order->status === 'invoiced' ? false : null);
    } else {
        Event::listen('eloquent.creating: '.Invoice::class, static function (): never {
            throw new RuntimeException('Synthetic internal persistence diagnostic');
        });
    }

    Livewire::test(ListSalesOrders::class)
        ->callAction(TestAction::make('convertToInvoice')->table($this->salesOrder))
        ->assertNotified($notice);
    expect(Invoice::count())->toBe(0)
        ->and(InvoiceItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0)
        ->and($this->salesOrder->fresh()->status)->toBe('confirmed');
    Http::assertNothingSent();
})->with([
    ['order status', 'The sales order invoice status could not be saved.'],
    ['storage exception', 'Could not create the invoice. Please retry.'],
]);

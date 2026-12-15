<?php

declare(strict_types=1);

use App\Filament\App\Resources\Estimates\Pages\ListEstimates;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\SalesOrderService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $customer = Customer::factory()->create(['team_id' => $team->id]);
    $this->reliableQuote = Estimate::factory()->create(['team_id' => $team->id,
        'customer_id' => $customer->id, 'status' => 'accepted', 'tax_rate_id' => null]);
    foreach (['first', 'second'] as $name) {
        $this->reliableQuote->items()->create(['description' => $name, 'quantity' => 1, 'unit_price' => '11.25',
            'amount' => '11.25', 'tax_amount' => '0.00']);
    }
    $this->reliableQuote->refresh();
});

it('rolls back the direct draft conversion if header, line, or link persistence is refused', function (string $stage, string $message): void {
    $quote = $this->reliableQuote;
    match ($stage) {
        'header' => Event::listen('eloquent.creating: '.Invoice::class, static fn (): bool => false),
        'line' => Event::listen('eloquent.creating: '.InvoiceItem::class, static fn (InvoiceItem $item): ?bool => $item->description === 'second' ? false : null),
        'link' => Event::listen('eloquent.updating: '.Estimate::class, static fn (Estimate $item): ?bool => $item->isDirty('invoice_id') ? false : null),
    };

    expect(fn () => $quote->convertToInvoice())->toThrow(DomainException::class, $message)
        ->and($quote->fresh()->invoice_id)->toBeNull()
        ->and($quote->fresh()->status)->toBe('accepted')
        ->and(Invoice::count())->toBe(0)
        ->and(InvoiceItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['header', 'The estimate invoice draft could not be saved.'],
    ['line', 'An estimate invoice line could not be saved.'],
    ['link', 'The estimate invoice link could not be saved.'],
]);

it('keeps the approved quote available when order persistence cannot finish', function (string $stage, string $message): void {
    if ($stage === 'header') {
        Event::listen('eloquent.creating: '.SalesOrder::class, static fn (): bool => false);
    } else {
        Event::listen('eloquent.creating: '.SalesOrderItem::class, static fn (SalesOrderItem $item): ?bool => $item->description === 'second' ? false : null);
    }
    $quote = $this->reliableQuote;
    expect(fn () => app(SalesOrderService::class)->createFromEstimate($quote))->toThrow(DomainException::class, $message)
        ->and($quote->fresh()->status)->toBe('accepted')
        ->and(SalesOrder::count())->toBe(0)
        ->and(SalesOrderItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['header', 'The sales order could not be saved.'],
    ['line', 'A sales order line could not be saved.'],
]);

it('keeps the confirmed order and its lines unchanged when the resulting invoice cannot all be saved', function (string $stage, string $message): void {
    $service = app(SalesOrderService::class);
    $order = $service->createFromEstimate($this->reliableQuote);
    if ($stage === 'header') {
        Event::listen('eloquent.creating: '.Invoice::class, static fn (): bool => false);
    } else {
        Event::listen('eloquent.creating: '.InvoiceItem::class, static fn (InvoiceItem $item): ?bool => $item->description === 'second' ? false : null);
    }

    expect(fn () => $service->convertToInvoice($order))->toThrow(DomainException::class, $message)
        ->and($order->fresh()->status)->toBe('confirmed')
        ->and($order->items()->count())->toBe(2)
        ->and(Invoice::count())->toBe(0)
        ->and(InvoiceItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['header', 'The sales order invoice draft could not be saved.'],
    ['line', 'A sales order invoice line could not be saved.'],
]);

it('creates an ordinary synthetic sales order from the native accepted-quote screen with no postings', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $record = $this->reliableQuote->fresh();
    Filament::setTenant($record->team, isQuiet: true);
    $action = TestAction::make('convertToSalesOrder')->table($record);
    Livewire::test(ListEstimates::class)
        ->callAction($action)->assertNotified('Sales order created');

    $order = SalesOrder::sole();
    expect($order->team_id)->toBe($record->team_id)
        ->and($order->status)->toBe('confirmed')
        ->and($order->items()->count())->toBe(2)
        ->and($record->fresh()->invoice_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(0);
    Livewire::test(ListEstimates::class)
        ->assertActionHidden($action)
        ->assertActionHidden(TestAction::make('convert_to_invoice')->table($record));
    Http::assertNothingSent();
});

it('explains why an ordinary synthetic order was not created without notifying a customer', function (bool $unexpected, string $notice): void {
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $record = $this->reliableQuote->fresh();
    Filament::setTenant($record->team, isQuiet: true);
    Event::listen('eloquent.creating: '.SalesOrder::class, static function () use ($unexpected): bool {
        if ($unexpected) {
            throw new RuntimeException('Synthetic private storage diagnostic.');
        }

        return false;
    });
    $before = $record->getRawOriginal();
    Livewire::test(ListEstimates::class)
        ->callAction(TestAction::make('convertToSalesOrder')->table($record))
        ->assertNotified($notice)->assertNotNotified('Sales order created')
        ->assertDontSee('Synthetic private storage diagnostic.');
    expect($record->fresh()->getRawOriginal())->toBe($before)
        ->and(SalesOrder::count())->toBe(0)
        ->and(SalesOrderItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    [false, 'The sales order could not be saved.'],
    [true, 'Could not create the sales order. Please retry.'],
]);

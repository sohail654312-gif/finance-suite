<?php

declare(strict_types=1);

use App\Filament\App\Resources\DelayedCharges\Pages\CreateDelayedCharge;
use App\Filament\App\Resources\DelayedCharges\Pages\ListDelayedCharges;
use App\Models\Account;
use App\Models\Customer;
use App\Models\DelayedCharge;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->chargeOwner = User::factory()->create();
    $this->chargeTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->chargeOwner);
    $this->independentCustomer = Customer::factory()->create(['team_id' => $this->chargeTeam->id]);
    $this->actingAs($this->chargeOwner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->chargeTeam, isQuiet: true);
    $this->draftInvoice = Invoice::factory()->create(['customer_id' => $this->independentCustomer->id, 'team_id' => $this->chargeTeam->id,
        'total_amount' => '0.00', 'payment_status' => 'pending', 'approval_status' => 'pending', 'invoice_date' => '2026-12-05']);
});

it('adds one tracked line and updates the draft subtotal on the native delayed-charge action', function (): void {
    $this->draftInvoice->items()->create(['description' => 'Existing service', 'quantity' => 1, 'unit_price' => '40.00']);
    Livewire::test(CreateDelayedCharge::class)->fillForm(['customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic service call', 'quantity' => 2, 'unit_price' => '7.33'])
        ->call('create')->assertHasNoFormErrors();
    $charge = DelayedCharge::sole();
    expect((int) $charge->team_id)->toBe((int) $this->chargeTeam->id);
    Livewire::test(ListDelayedCharges::class)->callAction(TestAction::make('add_to_invoice')->table($charge),
        data: ['invoice_id' => $this->draftInvoice->id])->assertHasNoActionErrors()->assertNotified('Charge added to draft invoice');
    $line = $this->draftInvoice->items()->where('description', 'Synthetic service call')->sole();
    expect($line->amount)->toBe('14.66')
        ->and($this->draftInvoice->fresh()->total_amount)->toBe('54.66')
        ->and($charge->fresh()->status)->toBe('invoiced')
        ->and((int) $charge->fresh()->invoice_id)->toBe((int) $this->draftInvoice->id);
    expect(fn () => $charge->addToInvoice($this->draftInvoice->id))->toThrow(DomainException::class, 'already been invoiced')
        ->and($this->draftInvoice->items()->count())->toBe(2)->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('does not convert a voided charge or rewrite a reviewed or unreconciled draft', function (string $state): void {
    $charge = DelayedCharge::forceCreate(['team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic charge', 'quantity' => 1, 'unit_price' => '6.00']);
    match ($state) {
        'void' => $charge->void(),
        'reviewed' => $this->draftInvoice->update(['approval_status' => 'approved']),
        'unreconciled' => $this->draftInvoice->update(['total_amount' => '2.00']),
    };
    $before = $this->draftInvoice->fresh()->getRawOriginal();
    expect(fn () => $charge->addToInvoice($this->draftInvoice->id))->toThrow(DomainException::class)
        ->and($this->draftInvoice->items()->count())->toBe(0)
        ->and($this->draftInvoice->fresh()->getRawOriginal())->toBe($before)
        ->and($charge->fresh()->invoice_id)->toBeNull()->and(JournalEntry::count())->toBe(0);
})->with(['void', 'reviewed', 'unreconciled']);

it('lets a viewer read the delayed charge but not add it, edit it or void it', function (): void {
    $charge = DelayedCharge::forceCreate(['team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic charge', 'quantity' => 1, 'unit_price' => '6.00']);
    $viewer = User::factory()->create(['current_team_id' => $this->chargeTeam->id]);
    $this->chargeTeam->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());
    Livewire::test(ListDelayedCharges::class)->assertCanSeeTableRecords([$charge])
        ->assertActionHidden(TestAction::make('add_to_invoice')->table($charge))
        ->assertActionHidden(TestAction::make('edit')->table($charge))
        ->assertActionHidden(TestAction::make('void')->table($charge));
    expect($charge->fresh()->status)->toBe('pending')->and($this->draftInvoice->items()->count())->toBe(0);
});

it('rolls the draft line back when the charge link cannot be persisted', function (): void {
    $charge = DelayedCharge::forceCreate(['team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic charge', 'quantity' => 1, 'unit_price' => '6.00']);
    $events = DelayedCharge::getEventDispatcher();
    DelayedCharge::setEventDispatcher(clone $events);
    try {
        DelayedCharge::updating(fn (DelayedCharge $stored): ?bool => $stored->isDirty('invoice_id') ? false : null);
        expect(fn () => $charge->addToInvoice($this->draftInvoice->id))->toThrow(DomainException::class, 'link could not be recorded')
            ->and($this->draftInvoice->items()->count())->toBe(0)
            ->and($this->draftInvoice->fresh()->total_amount)->toBe('0.00')
            ->and($charge->fresh()->status)->toBe('pending')
            ->and(JournalEntry::count())->toBe(0);
    } finally {
        DelayedCharge::setEventDispatcher($events);
    }
    Http::assertNothingSent();
});

it('keeps an unreconciled charge and its intended invoice unchanged when the panel cannot verify totals', function (): void {
    $charge = DelayedCharge::forceCreate([
        'team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic unreconciled service',
        'quantity' => 2, 'unit_price' => '7.33',
    ]);
    $this->draftInvoice->update(['total_amount' => '70.00']);
    $before = $this->draftInvoice->fresh()->getRawOriginal();
    Livewire::test(ListDelayedCharges::class)->callAction(TestAction::make('add_to_invoice')->table($charge),
        data: ['invoice_id' => $this->draftInvoice->id])->assertNotified('Charge not added')->assertNotNotified('Charge added to draft invoice');
    expect($charge->fresh()->isPending())->toBeTrue()
        ->and($this->draftInvoice->fresh()->getRawOriginal())->toBe($before)
        ->and($this->draftInvoice->items()->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('does not claim a delayed charge was voided when the database does not accept the status update', function (): void {
    $charge = DelayedCharge::forceCreate([
        'team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic pending service',
        'quantity' => 2, 'unit_price' => '7.33',
    ]);
    $before = $charge->fresh()->getRawOriginal();
    DelayedCharge::updating(static fn (DelayedCharge $stored): ?bool => $stored->isDirty('status') ? false : null);
    Livewire::test(ListDelayedCharges::class)
        ->callAction(TestAction::make('void')->table($charge))->assertNotified('Charge not voided');
    expect($charge->fresh()->getRawOriginal())->toBe($before)
        ->and($this->draftInvoice->items()->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('does not retain a draft-line change when the line cannot be saved or its stored amount cannot be verified', function (string $readback): void {
    $charge = DelayedCharge::forceCreate([
        'team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic separately tracked visit',
        'quantity' => 2, 'unit_price' => '7.33',
    ]);
    $invoiceBefore = $this->draftInvoice->fresh()->getRawOriginal();
    $chargeBefore = $charge->fresh()->getRawOriginal();
    $dispatcher = InvoiceItem::getEventDispatcher();
    InvoiceItem::setEventDispatcher(clone $dispatcher);
    try {
        if ($readback === 'declined write') {
            InvoiceItem::creating(static fn (): bool => false);
        } else {
            InvoiceItem::created(static function (InvoiceItem $item): void {
                $item->getConnection()->table($item->getTable())->where($item->getKeyName(), $item->getKey())
                    ->update(['amount' => '8.77']);
            });
        }
        expect(fn () => $charge->addToInvoice($this->draftInvoice->id))
            ->toThrow(DomainException::class, 'revised subtotal could not be verified')
            ->and($this->draftInvoice->items()->count())->toBe(0)
            ->and($this->draftInvoice->fresh()->getRawOriginal())->toBe($invoiceBefore)
            ->and($charge->fresh()->getRawOriginal())->toBe($chargeBefore)
            ->and(JournalEntry::count())->toBe(0);
    } finally {
        InvoiceItem::setEventDispatcher($dispatcher);
    }
    Http::assertNothingSent();
})->with(['declined write', 'inconsistent readback']);

it('preserves a delayed charge with inconsistent stored amount for review and leaves the invoice untouched', function (): void {
    $charge = DelayedCharge::forceCreate([
        'team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'charge_date' => '2026-12-01', 'description' => 'Synthetic historic service',
        'quantity' => 2, 'unit_price' => '7.33',
    ]);
    $charge->getConnection()->table($charge->getTable())->where($charge->getKeyName(), $charge->getKey())
        ->update(['amount' => '13.11']);
    $invoiceBefore = $this->draftInvoice->fresh()->getRawOriginal();

    expect(fn () => $charge->addToInvoice($this->draftInvoice->id))
        ->toThrow(DomainException::class, 'does not match its quantity and unit price')
        ->and($this->draftInvoice->items()->count())->toBe(0)
        ->and($this->draftInvoice->fresh()->getRawOriginal())->toBe($invoiceBefore)
        ->and($charge->fresh()->status)->toBe('pending')
        ->and($charge->fresh()->amount)->toBe('13.11')
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps the native delayed charge draft recoverable when the store refuses the new row', function (): void {
    $before = $this->draftInvoice->fresh()->getRawOriginal();
    $events = DelayedCharge::getEventDispatcher();
    DelayedCharge::setEventDispatcher(clone $events);
    try {
        DelayedCharge::creating(static fn (): bool => false);
        Livewire::test(CreateDelayedCharge::class)->fillForm([
            'customer_id' => $this->independentCustomer->getKey(), 'charge_date' => '2026-12-16',
            'description' => 'Synthetic refused service', 'quantity' => 2, 'unit_price' => '18.16',
        ])->call('create')->assertHasFormErrors(['description']);
    } finally {
        DelayedCharge::setEventDispatcher($events);
    }
    expect(DelayedCharge::query()->count())->toBe(0)
        ->and($this->draftInvoice->fresh()->getRawOriginal())->toBe($before)
        ->and($this->draftInvoice->items()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('normalises an omitted status on a local legacy import without making a journal or updating its customer invoice', function (): void {
    $charge = DelayedCharge::forceCreate([
        'team_id' => $this->chargeTeam->getKey(), 'customer_id' => $this->independentCustomer->getKey(),
        'charge_date' => '2026-12-16', 'description' => 'Synthetic blank legacy status', 'quantity' => 2,
        'unit_price' => '4.53', 'status' => '',
    ])->refresh();
    expect($charge->status)->toBe('pending')
        ->and($charge->amount)->toBe('9.06')
        ->and($charge->invoice_id)->toBeNull()
        ->and($this->draftInvoice->items()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps a delayed charge pending when its account projection cannot be verified', function (): void {
    $account = Account::factory()->create([
        'team_id' => $this->chargeTeam->id, 'user_id' => $this->chargeOwner->id, 'account_type' => 'revenue',
    ]);
    $charge = DelayedCharge::forceCreate(['team_id' => $this->chargeTeam->id, 'customer_id' => $this->independentCustomer->id,
        'account_id' => $account->getKey(), 'charge_date' => '2026-12-01', 'description' => 'Synthetic service',
        'quantity' => 1, 'unit_price' => '11.20']);
    $scopes = $account->getAllGlobalScopes();
    try {
        Account::addGlobalScope('unavailableAccount', fn ($query) => $query->whereKeyNot($account->getKey()));
        expect(fn () => $charge->addToInvoice($this->draftInvoice->id))
            ->toThrow(DomainException::class, 'account must belong to this workspace');
    } finally {
        $account->setAllGlobalScopes($scopes);
    }
    expect($charge->fresh()->status)->toBe('pending')->and($charge->fresh()->invoice_id)->toBeNull()
        ->and($this->draftInvoice->items()->count())->toBe(0)->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

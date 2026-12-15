<?php

declare(strict_types=1);

use App\Filament\App\Resources\PurchaseRequests\Pages\ListPurchaseRequests;
use App\Models\ApprovalRule;
use App\Models\JournalEntry;
use App\Models\PaymentTerm;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->purchaseTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->purchaseTeam, isQuiet: true);
    $term = PaymentTerm::create(['payment_term_name' => 'Synthetic terms', 'payment_term_description' => 'Synthetic terms only',
        'payment_term_number_of_days' => 30]);
    $supplier = Supplier::create(['payment_term_id' => $term->getKey(), 'supplier_first_name' => 'Synthetic',
        'supplier_last_name' => 'Supply', 'supplier_email' => 'supply@example.test', 'supplier_tin' => 123456789,
        'supplier_address' => 'Synthetic location', 'supplier_phone_number' => '0000000000', 'supplier_limit_credit' => 200]);
    $this->purchaseDraft = PurchaseRequest::create(['team_id' => $this->purchaseTeam->id, 'supplier_id' => $supplier->getKey(),
        'request_date' => '2026-12-15', 'total_amount' => '24.20', 'status' => 'draft', 'approval_status' => 'approved']);
    foreach (['first', 'second'] as $description) {
        $this->purchaseDraft->items()->create(['description' => $description, 'quantity' => 1, 'unit_price' => '12.10']);
    }
});

it('requires the actual purchaser review evidence before drawing an order from an approved status', function (): void {
    ApprovalRule::create(['team_id' => $this->purchaseTeam->id, 'approvable_type' => 'PurchaseRequest',
        'min_amount' => '1.00', 'steps' => ['manager'], 'is_active' => true]);
    Livewire::test(ListPurchaseRequests::class)
        ->callAction(TestAction::make('convertToPurchaseOrder')->table($this->purchaseDraft))
        ->assertNotified('The current document requires approval of its submitted financial facts.');
    expect(PurchaseOrder::count())->toBe(0)
        ->and(PurchaseOrderItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('leaves a request available for retry without saving a partial order or notifying a supplier', function (string $stage, string $notice): void {
    match ($stage) {
        'header' => Event::listen('eloquent.creating: '.PurchaseOrder::class, static fn (): bool => false),
        'line' => Event::listen('eloquent.creating: '.PurchaseOrderItem::class, static fn (PurchaseOrderItem $item): ?bool => $item->description === 'second' ? false : null),
        'storage' => Event::listen('eloquent.creating: '.PurchaseOrder::class, static fn (): never => throw new RuntimeException('Synthetic data layer failure')),
    };
    $before = $this->purchaseDraft->fresh()->getRawOriginal();
    Livewire::test(ListPurchaseRequests::class)
        ->callAction(TestAction::make('convertToPurchaseOrder')->table($this->purchaseDraft))
        ->assertNotified($notice);
    expect($this->purchaseDraft->fresh()->getRawOriginal())->toBe($before)
        ->and(PurchaseOrder::count())->toBe(0)
        ->and(PurchaseOrderItem::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['header', 'The purchase order draft could not be saved.'],
    ['line', 'A purchase order line could not be saved.'],
    ['storage', 'Could not create the purchase order. Please retry.'],
]);

it('reports a failed review submission without changing an unapproved request', function (): void {
    $this->purchaseDraft->update(['approval_status' => 'pending']);
    $before = $this->purchaseDraft->fresh()->getRawOriginal();
    $this->mock(ApprovalService::class, fn ($service) => $service->shouldReceive('submit')->once()->andThrow(new RuntimeException('Synthetic review service unavailable')));
    Livewire::test(ListPurchaseRequests::class)
        ->callAction(TestAction::make('submitForApproval')->table($this->purchaseDraft))
        ->assertNotified('Could not submit. Please retry.');
    expect($this->purchaseDraft->fresh()->getRawOriginal())->toBe($before)
        ->and(PurchaseOrder::count())->toBe(0);
    Http::assertNothingSent();
});

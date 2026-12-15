<?php

declare(strict_types=1);

use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\PurchaseRequests\Pages\ListPurchaseRequests;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\JournalEntry;
use App\Models\PaymentTerm;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProcurementService;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

it('keeps purchasing review evidence when an independently approved request becomes one draft order', function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(new DateTimeImmutable('2026-06-16T09:00:00Z'));
    $maker = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($maker);
    $maker = $maker->fresh();
    $reviewer = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($reviewer, ['role' => 'accountant']);
    setPermissionsTeamId($team->getKey());
    $reviewer->assignRole(Role::findOrCreate('manager', 'web'));
    $this->actingAs($maker);
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $term = PaymentTerm::create(['payment_term_name' => 'Synthetic 30 days', 'payment_term_description' => 'Synthetic net 30',
        'payment_term_number_of_days' => 30]);
    $supplier = Supplier::create(['payment_term_id' => $term->getKey(), 'supplier_first_name' => 'Synthetic',
        'supplier_last_name' => 'Materials', 'supplier_email' => 'materials@example.test', 'supplier_tin' => 123456789,
        'supplier_address' => 'Synthetic address', 'supplier_phone_number' => '0000000000', 'supplier_limit_credit' => 1000]);
    $purchase = PurchaseRequest::create(['team_id' => $team->getKey(), 'supplier_id' => $supplier->getKey(),
        'request_date' => '2026-06-16', 'total_amount' => '119.09', 'status' => 'draft']);
    $purchase->items()->createMany([
        ['description' => 'Synthetic fasteners', 'quantity' => 2, 'unit_price' => '17.26'],
        ['description' => 'Synthetic brackets', 'quantity' => 3, 'unit_price' => '28.19'],
    ]);
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'PurchaseRequest',
        'min_amount' => '100.00', 'steps' => ['manager'], 'is_active' => true]);

    $table = fn () => Livewire::test(ListPurchaseRequests::class);
    $table()->assertTableActionHidden('convertToPurchaseOrder', $purchase)
        ->callTableAction('submitForApproval', $purchase)->assertNotified('Submitted for approval');
    $request = $purchase->approvalRequest()->sole();
    $step = $request->steps()->sole();
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$step]);
    $this->actingAs($reviewer);
    Livewire::test(PendingApprovals::class)->callTableAction('reject', $step, data: ['reason' => 'Confirm synthetic delivery date'])
        ->assertNotified('Step rejected');
    $this->actingAs($maker);
    $table()->assertTableActionHidden('convertToPurchaseOrder', $purchase->fresh());
    expect(PurchaseOrder::count())->toBe(0)->and($step->fresh()->reason)->toBe('Confirm synthetic delivery date')
        ->and($step->fresh()->decided_by)->toBe($reviewer->getKey());

    $table()->callTableAction('submitForApproval', $purchase->fresh())->assertNotified('Submitted for approval');
    $freshRequest = $purchase->morphMany(ApprovalRequest::class, 'approvable')->where('status', 'pending')->sole();
    $freshStep = $freshRequest->steps()->sole();
    $this->actingAs($reviewer);
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $freshStep)->assertNotified('Step approved');
    $this->actingAs($maker);
    $evidence = fn () => [$request->fresh()->getRawOriginal(), $step->fresh()->getRawOriginal(),
        $freshRequest->fresh()->getRawOriginal(), $freshStep->fresh()->getRawOriginal()];
    $before = $evidence();
    $cachedApproved = $purchase->fresh();
    DB::beginTransaction();
    try {
        $purchase->fresh()->update(['approval_status' => 'rejected']);
        expect(fn () => app(ProcurementService::class)->createPurchaseOrderFromRequest($cachedApproved))
            ->toThrow(DomainException::class, 'Only an approved purchase request can become a purchase order.');
        expect(PurchaseOrder::count())->toBe(0)->and($evidence())->toBe($before);
    } finally {
        DB::rollBack();
    }

    $table()->callTableAction('convertToPurchaseOrder', $purchase->fresh())->assertNotified('Purchase order created');
    $order = $purchase->purchaseOrder()->sole();
    expect($order->team_id)->toBe($team->getKey())->and($order->supplier_id)->toBe($supplier->getKey())
        ->and($order->status)->toBe('draft')->and($order->total_amount)->toBe('119.09')
        ->and($order->items()->pluck('total_price', 'description')->sortKeys()->all())
        ->toBe(['Synthetic brackets' => '84.57', 'Synthetic fasteners' => '34.52'])
        ->and($evidence())->toBe($before)->and(JournalEntry::count())->toBe(0);
    $table()->assertTableActionHidden('convertToPurchaseOrder', $purchase->fresh());
    expect(PurchaseOrder::count())->toBe(1)->and($freshRequest->fresh()->approved_amount)->toBe('119.09');
});

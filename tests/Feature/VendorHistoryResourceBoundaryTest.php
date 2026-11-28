<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\Vendors\Pages\EditVendor;
use App\Filament\Admin\Resources\Vendors\VendorResource;
use App\Models\Bill;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Models\VendorCreditApplication;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Liberu\Foundation\RolesPermissions\Models\Role;
use Livewire\Livewire;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    setPermissionsTeamId($team->getKey());
    $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web', 'team_id' => $team->getKey()]);
    $owner->assignRole($role);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($team);
    $this->vendorHistoryTeam = $team;
    $this->vendorHistoryVendor = Vendor::factory()->create([
        'team_id' => $team->getKey(), 'phone' => '02012345678', 'status' => 'active',
    ]);
    $this->vendorHistoryBill = Bill::factory()->create([
        'team_id' => $team->getKey(), 'vendor_id' => $this->vendorHistoryVendor->getKey(),
        'total_amount' => '100.00', 'amount_paid' => '0.00', 'status' => 'open',
        'payment_status' => 'unpaid', 'due_date' => '2027-01-01',
    ]);
    $this->vendorHistoryCredit = VendorCredit::create([
        'vendor_id' => $this->vendorHistoryVendor->getKey(), 'credit_date' => '2026-11-01', 'total_amount' => '100.00',
    ]);
    $this->vendorHistoryCredit->applyToBill($this->vendorHistoryBill->getKey(), '60.00');
});

it('hides deletion of an allocated vendor and supports inactivation through the actual edit page', function (): void {
    expect(VendorResource::canDelete($this->vendorHistoryVendor))->toBeFalse();
    Livewire::test(EditVendor::class, ['record' => $this->vendorHistoryVendor->getRouteKey()])
        ->assertOk()
        ->assertActionHidden('delete')
        ->fillForm(['status' => 'inactive'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->vendorHistoryVendor->fresh()->status)->toBe('inactive')
        ->and($this->vendorHistoryBill->fresh()->total_amount)->toBe('100.00')
        ->and($this->vendorHistoryCredit->fresh()->amount_applied)->toBe('60.00')
        ->and(VendorCreditApplication::sole()->amount_applied)->toBe('60.00');
});

it('retains authorized deletion for an unallocated vendor without touching other financial history', function (): void {
    $vendor = Vendor::factory()->create(['team_id' => $this->vendorHistoryTeam->getKey(), 'phone' => '02012345679']);
    expect(VendorResource::canDelete($vendor))->toBeTrue();
    Livewire::test(EditVendor::class, ['record' => $vendor->getRouteKey()])
        ->assertOk()
        ->assertActionVisible('delete')
        ->callAction('delete')
        ->assertHasNoActionErrors();

    expect($vendor->fresh())->toBeNull()
        ->and($this->vendorHistoryVendor->fresh())->not->toBeNull()
        ->and($this->vendorHistoryCredit->fresh()->amount_applied)->toBe('60.00')
        ->and(VendorCreditApplication::count())->toBe(1);
});

it('preserves cash payment history when a vendor has no credit applications', function (): void {
    $vendor = Vendor::factory()->create(['team_id' => $this->vendorHistoryTeam->getKey(), 'phone' => '02012345679']);
    $bill = Bill::factory()->create([
        'team_id' => $this->vendorHistoryTeam->getKey(), 'vendor_id' => $vendor->getKey(),
        'total_amount' => '100.00', 'amount_paid' => '0.00', 'status' => 'open',
        'payment_status' => 'unpaid', 'due_date' => '2027-01-01',
    ]);
    $bill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '20.00']);

    expect($vendor->hasCreditAllocationHistory())->toBeFalse()
        ->and($vendor->hasBillPaymentHistory())->toBeTrue()
        ->and(VendorResource::canDelete($vendor))->toBeFalse()
        ->and(fn () => $vendor->delete())->toThrow(DomainException::class)
        ->and(fn () => $vendor->deleteQuietly())->toThrow(DomainException::class);

    Livewire::test(EditVendor::class, ['record' => $vendor->getRouteKey()])
        ->assertOk()
        ->assertActionHidden('delete')
        ->fillForm(['status' => 'inactive'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($vendor->fresh()->status)->toBe('inactive')
        ->and($bill->fresh()->amount_paid)->toBe('20.00')
        ->and($bill->payments()->sole()->amount)->toBe('20.00');
});

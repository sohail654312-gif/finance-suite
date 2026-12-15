<?php

declare(strict_types=1);

use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Models\Account;
use App\Models\Bill;
use App\Models\JournalEntry;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TeamManagementService;
use App\Support\NativeDraftTaxPreview;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('uses exact arithmetic and only a current supported local configured rate for a draft preview', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $tenant = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $rate = TaxRate::factory()->create(['team_id' => $tenant->getKey(), 'rate' => '7.25', 'is_active' => true, 'is_compound' => false]);
    $before = $rate->fresh()->getRawOriginal();
    expect(NativeDraftTaxPreview::amount($rate->getKey(), '199.95'))->toBe('14.50')
        ->and(NativeDraftTaxPreview::amount((string) $rate->getKey(), '0.00'))->toBe('0.00')
        ->and(NativeDraftTaxPreview::amount($rate->getKey(), ['subtotal']))->toBeNull()
        ->and(NativeDraftTaxPreview::amount($rate->getKey(), null))->toBeNull()
        ->and(NativeDraftTaxPreview::amount(null, '199.95'))->toBeNull()
        ->and($rate->fresh()->getRawOriginal())->toBe($before);
    $rate->update(['is_active' => false]);
    expect(NativeDraftTaxPreview::amount($rate->getKey(), '199.95'))->toBeNull();
    $rate->update(['is_active' => true, 'is_compound' => true]);
    expect(NativeDraftTaxPreview::amount($rate->getKey(), '199.95'))->toBeNull();
    $rate->update(['is_compound' => false, 'rate' => -1]);
    expect(NativeDraftTaxPreview::amount($rate->getKey(), '199.95'))->toBeNull()
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('refreshes and clears the normal bill editor tax preview without writing an accounting value', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $tenant = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($tenant, isQuiet: true);
    $rate = TaxRate::factory()->create(['team_id' => $tenant->getKey(), 'rate' => '7.25', 'is_active' => true, 'is_compound' => false]);
    $supplier = Vendor::factory()->create(['team_id' => $tenant->getKey()]);
    $account = Account::factory()->create(['team_id' => $tenant->getKey(), 'account_type' => 'expense', 'normal_balance' => 'debit']);
    $bill = Bill::factory()->create(['team_id' => $tenant->getKey(), 'vendor_id' => $supplier->getKey(), 'status' => 'draft', 'total_amount' => '0.00']);
    $bill->items()->create(['account_id' => $account->getKey(), 'description' => 'Synthetic item', 'quantity' => 1, 'unit_price' => '199.95']);
    $before = $bill->fresh()->getRawOriginal();

    $editor = Livewire::test(EditBill::class, ['record' => $bill->getRouteKey()])
        ->assertSuccessful()->set('data.tax_rate_id', $rate->getKey());
    expect((float) $editor->get('data.tax_amount'))->toBe(14.5);
    $editor->set('data.tax_rate_id', null);
    expect($editor->get('data.tax_amount'))->toBeNull()
        ->and($bill->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

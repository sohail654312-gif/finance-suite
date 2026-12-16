<?php

declare(strict_types=1);

use App\Filament\App\Resources\Categories\Pages\EditCategory;
use App\Filament\App\Resources\RefundReceipts\Pages\CreateRefundReceipt;
use App\Filament\App\Resources\RefundReceipts\Pages\EditRefundReceipt;
use App\Filament\App\Resources\SalesReceipts\Pages\CreateSalesReceipt;
use App\Filament\App\Resources\SalesReceipts\Pages\EditSalesReceipt;
use App\Filament\App\Resources\VendorCredits\Pages\CreateVendorCredit;
use App\Filament\App\Resources\VendorCredits\Pages\EditVendorCredit;
use App\Models\Category;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\RefundReceipt;
use App\Models\SalesReceipt;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->receiptTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->receiptTeam, isQuiet: true);
});

it('stores and revises a synthetic receipt or vendor adjustment at the native forms with exact cents', function (string $kind): void {
    $customer = Customer::factory()->create(['team_id' => $this->receiptTeam->getKey()]);
    $vendor = Vendor::factory()->create(['team_id' => $this->receiptTeam->getKey()]);
    [$create, $edit, $model, $inputs, $status] = match ($kind) {
        'sale' => [CreateSalesReceipt::class, EditSalesReceipt::class, SalesReceipt::class,
            ['customer_id' => $customer->getKey(), 'sales_receipt_date' => '2026-12-14',
                'payment_method' => 'cash', 'status' => 'completed'], 'completed'],
        'refund' => [CreateRefundReceipt::class, EditRefundReceipt::class, RefundReceipt::class,
            ['customer_id' => $customer->getKey(), 'refund_date' => '2026-12-14',
                'payment_method' => 'cash', 'status' => 'draft'], 'draft'],
        'vendor credit' => [CreateVendorCredit::class, EditVendorCredit::class, VendorCredit::class,
            ['vendor_id' => $vendor->getKey(), 'credit_date' => '2026-12-14', 'reason' => 'billing_error', 'status' => 'open'], 'open'],
    };

    $restoreRepeater = Repeater::fake();
    try {
        Livewire::test($create)->fillForm($inputs + ['items' => [
            ['description' => 'Synthetic parts', 'quantity' => 3, 'unit_price' => '5.07'],
            ['description' => 'Synthetic labor', 'quantity' => 1, 'unit_price' => '1.11'],
        ]])->call('create')->assertHasNoFormErrors();

        $record = $model::query()->sole();
        expect($record->total_amount)->toBe('16.32')
            ->and($record->status)->toBe($status)
            ->and($record->items()->count())->toBe(2);

        $page = Livewire::test($edit, ['record' => $record->getRouteKey()]);
        $items = $page->get('data.items');
        $key = array_search('Synthetic parts', array_column($items, 'description'), true);
        $key = array_keys($items)[$key];
        $page->set('data.items.'.$key.'.unit_price', '6.05')->call('save')->assertHasNoFormErrors();
        $revised = $record->fresh();
        expect($revised->total_amount)->toBe('19.26')
            ->and($revised->status)->toBe($status)
            ->and($revised->items()->count())->toBe(2)
            ->and($revised->items()->where('description', 'Synthetic parts')->sole()->unit_price)->toBe('6.05')
            ->and($revised->items()->where('description', 'Synthetic parts')->sole()->amount)->toBe('18.15')
            ->and(JournalEntry::query()->count())->toBe(0);
        if ($kind === 'vendor credit') {
            expect($revised->amount_remaining)->toBe('19.26')
                ->and($revised->applications()->count())->toBe(0);
        }
    } finally {
        $restoreRepeater();
    }
    Http::assertNothingSent();
})->with(['sale', 'refund', 'vendor credit']);

it('loads a child category with its saved parent and does not alter the chart while editing its name', function (): void {
    $parent = Category::create(['name' => 'Synthetic operations']);
    $category = Category::create(['name' => 'Synthetic venue', 'parent_id' => $parent->getKey()]);

    Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])
        ->assertActionExists('delete')->assertFormSet(['name' => 'Synthetic venue', 'parent_id' => $parent->getKey()])
        ->fillForm(['name' => 'Synthetic premises'])->call('save')->assertHasNoFormErrors();

    expect($category->fresh()->name)->toBe('Synthetic premises')
        ->and($category->fresh()->parent->getKey())->toBe($parent->getKey())
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('asks for the supplier adjustment reason before storing anything', function (): void {
    $vendor = Vendor::factory()->create(['team_id' => $this->receiptTeam->getKey()]);
    $restoreRepeater = Repeater::fake();
    try {
        Livewire::test(CreateVendorCredit::class)->fillForm([
            'vendor_id' => $vendor->getKey(), 'credit_date' => '2026-12-14', 'status' => 'open',
            'items' => [['description' => 'Synthetic overpayment', 'quantity' => 1, 'unit_price' => '4.99']],
        ])->call('create')->assertHasFormErrors(['reason' => 'required']);
    } finally {
        $restoreRepeater();
    }
    expect(VendorCredit::query()->count())->toBe(0);
    Http::assertNothingSent();
});

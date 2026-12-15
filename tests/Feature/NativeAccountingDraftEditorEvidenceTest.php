<?php

declare(strict_types=1);

use App\Filament\App\Resources\Assets\Pages\EditAsset;
use App\Filament\App\Resources\ForecastScenarios\Pages\EditForecastScenario;
use App\Filament\App\Resources\Invoices\Pages\EditInvoice;
use App\Filament\App\Resources\PaymentTerms\Pages\EditPaymentTerm;
use App\Filament\App\Resources\Plans\Pages\EditPlan;
use App\Filament\App\Resources\PurchaseRequests\Pages\EditPurchaseRequest;
use App\Filament\App\Resources\RevenueSchedules\Pages\EditRevenueSchedule;
use App\Filament\App\Resources\Subscriptions\Pages\EditSubscription;
use App\Filament\App\Resources\Suppliers\Pages\EditSupplier;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Customer;
use App\Models\ForecastScenario;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PaymentTerm;
use App\Models\Plan;
use App\Models\PurchaseRequest;
use App\Models\RevenueSchedule;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('opens a saved synthetic accounting draft in its native editor without generating postings or contacting anyone', function (string $kind): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);

    $saveInvoice = static fn (): Invoice => Invoice::factory()->create([
        'team_id' => $team->getKey(), 'invoice_number' => 'SYNTHETIC-DRAFT-10', 'total_amount' => '600.00',
        'customer_id' => Customer::factory()->create(['team_id' => $team->getKey()])->getKey(),
    ]);
    $savePlan = static fn (): Plan => Plan::create([
        'team_id' => $team->getKey(), 'name' => 'Synthetic billing plan', 'amount' => '7.25', 'interval' => 'monthly',
    ]);
    $saveTerm = static fn (): PaymentTerm => PaymentTerm::create([
        'payment_term_name' => 'Synthetic draft term', 'payment_term_description' => 'Synthetic editor fixture', 'payment_term_number_of_days' => 30,
    ]);
    [$pageType, $record, $key, $expected] = match ($kind) {
        'invoice' => [EditInvoice::class, $saveInvoice(), 'invoice_number', 'SYNTHETIC-DRAFT-10'],
        'forecast' => [EditForecastScenario::class, ForecastScenario::create([
            'team_id' => $team->getKey(), 'name' => 'Synthetic forecast draft',
        ]), 'name', 'Synthetic forecast draft'],
        'asset' => [EditAsset::class, Asset::forceCreate([
            'team_id' => $team->getKey(), 'asset_name' => 'Synthetic equipment', 'asset_cost' => '240.00',
            'useful_life_years' => 3, 'depreciation_method' => 'straight_line', 'salvage_value' => '0.00',
            'acquisition_date' => '2026-12-12', 'is_active' => true,
        ]), 'asset_name', 'Synthetic equipment'],
        'plan' => [EditPlan::class, $savePlan(), 'name', 'Synthetic billing plan'],
        'subscription' => [EditSubscription::class, Subscription::create([
            'team_id' => $team->getKey(), 'customer_id' => Customer::factory()->create(['team_id' => $team->getKey()])->getKey(),
            'plan_id' => $savePlan()->getKey(), 'status' => 'paused', 'started_at' => '2026-12-12', 'next_billing_date' => '2027-01-12',
        ]), 'status', 'paused'],
        'purchase' => [EditPurchaseRequest::class, PurchaseRequest::create([
            'team_id' => $team->getKey(), 'request_date' => '2026-12-12', 'total_amount' => '11.50', 'status' => 'draft',
        ]), 'status', 'draft'],
        'supplier' => [EditSupplier::class, Supplier::create([
            'payment_term_id' => $saveTerm()->getKey(), 'supplier_first_name' => 'Synthetic', 'supplier_last_name' => 'Supplier',
            'supplier_email' => 'synthetic@example.test', 'supplier_tin' => 123456789, 'supplier_address' => 'Synthetic office',
            'supplier_phone_number' => '0000000000', 'supplier_limit_credit' => '10.00',
        ]), 'supplier_first_name', 'Synthetic'],
        'term' => [EditPaymentTerm::class, $saveTerm(), 'payment_term_name', 'Synthetic draft term'],
        'revenue' => [EditRevenueSchedule::class, RevenueSchedule::create([
            'team_id' => $team->getKey(), 'invoice_id' => $saveInvoice()->getKey(), 'total_amount' => '600.00',
            'start_date' => '2026-12-12', 'periods' => 6, 'status' => 'active',
            'deferred_account_id' => Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'liability'])->getKey(),
            'revenue_account_id' => Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'revenue'])->getKey(),
        ]), 'periods', '6'],
    };
    $prior = $record->fresh()->getRawOriginal();
    $editor = Livewire::test($pageType, ['record' => $record->getRouteKey()])->assertSuccessful()->assertActionExists('delete');
    if ($kind === 'supplier') {
        $editor->assertSee('Synthetic Supplier');
    }
    expect((string) $editor->get('data.'.$key))->toBe($expected)
        ->and($record->fresh()->getRawOriginal())->toBe($prior)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with(['invoice', 'forecast', 'asset', 'plan', 'subscription', 'purchase', 'supplier', 'term', 'revenue']);

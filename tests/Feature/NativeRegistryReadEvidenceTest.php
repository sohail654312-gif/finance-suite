<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\Budgets\Pages\EditBudget;
use App\Filament\Admin\Resources\Expenses\Pages\EditExpense;
use App\Filament\Admin\Resources\Payrolls\Pages\EditPayroll;
use App\Filament\App\Resources\AssetAcquisitions\Pages\EditAssetAcquisition;
use App\Filament\App\Resources\Companies\Pages\EditCompany;
use App\Filament\App\Resources\PurchaseOrders\Pages\EditPurchaseOrder;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use App\Filament\App\Resources\TimeEntries\Pages\EditTimeEntry;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetAcquisition;
use App\Models\Budget;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PaymentTerm;
use App\Models\Payroll;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

it('loads the persisted native accounting registry detail without changing its recorded values or creating settlements', function (string $kind, string $panel): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    if ($panel === 'admin') {
        setPermissionsTeamId($team->getKey());
        $role = (string) config('filament-shield.super_admin.name', 'super_admin');
        Role::findOrCreate($role, 'web');
        $owner->assignRole($role);
    }
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel($panel));
    Filament::setTenant($team, isQuiet: true);

    $saveAsset = static fn (): Asset => Asset::forceCreate([
        'team_id' => $team->getKey(), 'asset_name' => 'Synthetic asset registry', 'asset_cost' => '240.00',
        'useful_life_years' => 3, 'depreciation_method' => 'straight_line', 'salvage_value' => '0.00',
        'acquisition_date' => '2026-12-12', 'is_active' => true,
    ]);
    $saveSupplier = static fn (): Supplier => Supplier::create([
        'payment_term_id' => PaymentTerm::create(['payment_term_name' => 'Synthetic registry term',
            'payment_term_description' => 'Synthetic registry fixture', 'payment_term_number_of_days' => 30])->getKey(),
        'supplier_first_name' => 'Synthetic', 'supplier_last_name' => 'Registry',
        'supplier_email' => 'synthetic-registry@example.test', 'supplier_tin' => 987654321,
        'supplier_address' => 'Synthetic office', 'supplier_phone_number' => '0000000000', 'supplier_limit_credit' => '100.00',
    ]);
    $saveInvoice = static fn (): Invoice => Invoice::factory()->create([
        'team_id' => $team->getKey(), 'customer_id' => Customer::factory()->create(['team_id' => $team->getKey()])->getKey(),
        'total_amount' => '0.00',
    ]);
    $saveTime = static function () use ($saveInvoice, $team): TimeEntry {
        $invoice = $saveInvoice();

        return TimeEntry::forceCreate([
            'team_id' => $team->getKey(), 'customer_id' => $invoice->customer_id, 'invoice_id' => $invoice->getKey(),
            'description' => 'Registry time draft', 'start_time' => '2026-12-15 09:00:00',
            'end_time' => '2026-12-15 10:00:00', 'hourly_rate' => '27.50',
        ]);
    };
    $saveEmployee = static fn (): Employee => Employee::forceCreate([
        'team_id' => $team->getKey(), 'name' => 'Synthetic Payroll Person', 'email' => 'synthetic-payroll@example.test',
        'position' => 'Synthetic position', 'hire_date' => '2026-01-01', 'tax_id' => 'SYNTHETIC-TAX-ID',
    ]);

    [$page, $record, $field, $expected] = match ($kind) {
        'asset acquisition' => [EditAssetAcquisition::class, AssetAcquisition::forceCreate([
            'team_id' => $team->getKey(), 'asset_id' => $saveAsset()->getKey(), 'acquisition_date' => '2026-12-12', 'acquisition_price' => '150.75',
        ]), 'acquisition_price', '150.75'],
        'company' => [EditCompany::class, Company::factory()->create([
            'company_name' => 'Synthetic company registry', 'team_id' => $team->getKey(),
        ]), 'company_name', 'Synthetic company registry'],
        'purchase order' => [EditPurchaseOrder::class, PurchaseOrder::forceCreate([
            'team_id' => $team->getKey(), 'supplier_id' => $saveSupplier()->getKey(), 'po_number' => 'SYNTHETIC-REGISTRY-ORDER',
            'order_date' => '2026-12-15', 'total_amount' => '0.00', 'notes' => 'Synthetic registry order note',
        ]), 'notes', 'Synthetic registry order note'],
        'time' => [EditTimeEntry::class, $saveTime(), 'description', 'Registry time draft'],
        'budget' => [EditBudget::class, Budget::forceCreate([
            'team_id' => $team->getKey(), 'account_id' => Account::factory()->create(['team_id' => $team->getKey()])->getKey(),
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'planned_amount' => '125.00', 'description' => 'Synthetic registry budget',
        ]), 'description', 'Synthetic registry budget'],
        'expense' => [EditExpense::class, Expense::create([
            'team_id' => $team->getKey(), 'user_id' => $owner->getKey(), 'date' => '2026-12-15',
            'amount' => '25.20', 'description' => 'Synthetic registry expense',
        ]), 'description', 'Synthetic registry expense'],
        'payroll' => [EditPayroll::class, Payroll::forceCreate([
            'team_id' => $team->getKey(), 'employee_id' => $saveEmployee()->getKey(), 'base_salary' => '125.00', 'net_salary' => '125.00',
            'pay_period_start' => '2026-12-01', 'pay_period_end' => '2026-12-14', 'payment_date' => '2026-12-15', 'payment_status' => 'pending',
        ]), 'payment_status', 'pending'],
    };
    $before = $record->fresh()->getRawOriginal();
    $view = Livewire::test($page, ['record' => $record->getRouteKey()])->assertSuccessful()->assertActionExists('delete');

    expect((string) $view->get('data.'.$field))->toBe($expected)
        ->and($record->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['asset acquisition', 'app'], ['company', 'app'], ['purchase order', 'app'], ['time', 'app'],
    ['budget', 'admin'], ['expense', 'admin'], ['payroll', 'admin'],
]);

it('uses the generic supplier label until a record is selected', function (): void {
    $resource = SupplierResource::class;
    $before = Supplier::query()->count();

    expect($resource::getRecordTitle(null))->toBe($resource::getModelLabel())
        ->and(Supplier::query()->count())->toBe($before);
});

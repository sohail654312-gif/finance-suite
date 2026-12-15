<?php

declare(strict_types=1);

use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Customer\Resources\Invoices\Pages\ListPortalInvoices;
use App\Filament\Customer\Resources\Invoices\PortalInvoiceResource;
use App\Filament\Customer\Widgets\PortalBalanceWidget as CustomerBalance;
use App\Filament\Vendor\Resources\Bills\Pages\ListPortalBills;
use App\Filament\Vendor\Resources\Bills\PortalBillResource;
use App\Filament\Vendor\Resources\VendorCredits\PortalVendorCreditResource;
use App\Filament\Vendor\Widgets\PortalBalanceWidget as VendorBalance;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function portalOwner(): User
{
    $owner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($owner);

    return $owner->fresh();
}

function portalFinancialSnapshot(): array
{
    $tables = [
        'invoices' => 'id', 'invoice_items' => 'item_id', 'payments' => 'payment_id', 'bills' => 'bill_id',
        'bill_items' => 'item_id', 'bill_payments' => 'payment_id', 'vendor_credits' => 'vendor_credit_id',
        'journal_entries' => 'id', 'journal_entry_lines' => 'id', 'accounts' => 'id', 'approval_requests' => 'id',
        'credit_memo_applications' => 'application_id', 'vendor_credit_applications' => 'application_id',
        'documents' => 'id', 'document_versions' => 'id',
    ];

    return collect($tables)->map(fn (string $key, string $table): array => DB::table($table)->orderBy($key)->get()->all())->all();
}

it('renders both customers owned invoices, details and existing PDF without altering posted history', function (): void {
    $staff = portalOwner();
    $otherStaff = portalOwner();
    $team = Team::query()->findOrFail($staff->current_team_id);
    $otherTeam = Team::query()->findOrFail($otherStaff->current_team_id);
    $customer = Customer::factory()->create(['password' => str()->random(24), 'team_id' => $team->getKey(), 'customer_name' => 'Synthetic Portal Customer A']);
    $other = Customer::factory()->create(['password' => str()->random(24), 'team_id' => $otherTeam->getKey(), 'customer_name' => 'Synthetic Portal Customer B']);
    $this->actingAs($staff, 'web');
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_number' => 'PORTAL-INVOICE-A', 'total_amount' => '215.42', 'payment_status' => 'pending', 'invoice_date' => '2026-12-02']);
    app(InvoicePostingService::class)->post($invoice);
    $receipt = Payment::create(['team_id' => $team->getKey(), 'invoice_id' => $invoice->getKey(),
        'payment_date' => '2026-12-03', 'payment_amount' => '42.15']);
    app(PaymentPostingService::class)->post($receipt);
    $invoice->refresh();
    $paid = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_number' => 'PORTAL-INVOICE-PAID', 'total_amount' => '131.45', 'payment_status' => 'paid']);
    $foreign = Invoice::factory()->create(['team_id' => $otherTeam->getKey(), 'customer_id' => $other->getKey(),
        'invoice_number' => 'PORTAL-INVOICE-B', 'total_amount' => '807.71', 'payment_status' => 'pending']);
    $before = portalFinancialSnapshot();

    $this->actingAs($customer, 'customer');
    $this->get('/portal')->assertOk()->assertSee('Dashboard');
    $url = PortalInvoiceResource::getUrl(panel: 'customer');
    $this->get($url)->assertOk()->assertSee($invoice->invoice_number)->assertSee($paid->invoice_number)
        ->assertDontSee($foreign->invoice_number)->assertSee('215.42')->assertSee('partial');
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant(null);
    $details = Livewire::test(ListPortalInvoices::class)->assertCanSeeTableRecords([$invoice, $paid])->assertCanNotSeeTableRecords([$foreign])
        ->searchTable($invoice->invoice_number)->assertCanSeeTableRecords([$invoice])->assertCanNotSeeTableRecords([$paid, $foreign])
        ->assertActionVisible(TestAction::make('details')->table($invoice))
        ->mountAction(TestAction::make('details')->table($invoice))->assertActionMounted(TestAction::make('details')->table($invoice));
    $page = $details->instance();
    $schema = $page->getSchema($page->getMountedActionSchemaName());
    expect($page->getMountedAction()->getModalHeading())->toBe('Invoice details')
        ->and($page->getMountedAction()->getModalSubmitAction())->toBeNull()
        ->and($schema->getComponent('invoice_number')->getState())->toBe($invoice->invoice_number)
        ->and($schema->getComponent('total_amount')->getState())->toBe('215.42');
    Livewire::test(ListPortalInvoices::class)->callAction(TestAction::make('download')->table($invoice))
        ->assertFileDownloaded('invoice_PORTAL-INVOICE-A.pdf');
    Livewire::withoutLazyLoading()->test(CustomerBalance::class)->assertSee('Open invoice total')
        ->assertSee('215.42')->assertDontSee('131.45')->assertDontSee('807.71');

    session()->flush();
    Auth::forgetGuards();
    $this->actingAs($other, 'customer');
    $this->get($url)->assertOk()->assertSee($foreign->invoice_number)->assertDontSee($invoice->invoice_number)->assertDontSee($paid->invoice_number);
    expect($invoice->fresh()->journalEntry->is_posted)->toBeTrue()->and(portalFinancialSnapshot())->toEqual($before);
});

it('renders both vendors owned bills and existing credit history without permitting mutations', function (): void {
    $staff = portalOwner();
    $otherStaff = portalOwner();
    $team = Team::query()->findOrFail($staff->current_team_id);
    $otherTeam = Team::query()->findOrFail($otherStaff->current_team_id);
    $vendor = Vendor::factory()->create(['password' => str()->random(24), 'team_id' => $team->getKey()]);
    $other = Vendor::factory()->create(['password' => str()->random(24), 'team_id' => $otherTeam->getKey()]);
    $this->actingAs($staff, 'web');
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $expense = Account::query()->where('team_id', $team->getKey())->where('account_number', 5100)->sole();
    $bill = Bill::factory()->create(['team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(),
        'bill_number' => 'PORTAL-BILL-A', 'bill_date' => '2026-12-02', 'total_amount' => '0.00', 'status' => 'open']);
    $bill->items()->create(['account_id' => $expense->getKey(), 'description' => 'Synthetic payable', 'quantity' => 1, 'unit_price' => '52.17']);
    app(BillPostingService::class)->post($bill->refresh());
    $payment = $bill->recordPayment(['payment_date' => '2026-12-03', 'amount' => '11.04', 'payment_method' => 'cash']);
    app(BillPaymentPostingService::class)->post($payment);
    $bill->refresh();
    $paid = Bill::factory()->create(['team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(),
        'bill_number' => 'PORTAL-BILL-PAID', 'total_amount' => '99.41', 'payment_status' => 'paid']);
    $foreign = Bill::factory()->create(['team_id' => $otherTeam->getKey(), 'vendor_id' => $other->getKey(),
        'bill_number' => 'PORTAL-BILL-B', 'total_amount' => '998.27', 'payment_status' => 'unpaid']);
    $credit = VendorCredit::create(['team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(),
        'credit_date' => '2026-12-08', 'total_amount' => '13.49']);
    $this->actingAs($otherStaff, 'web');
    $outsideCredit = VendorCredit::create(['team_id' => $otherTeam->getKey(), 'vendor_id' => $other->getKey(),
        'credit_date' => '2026-12-08', 'total_amount' => '899.31']);
    $before = portalFinancialSnapshot();

    $this->actingAs($vendor, 'vendor');
    $this->get('/vendor-portal')->assertOk()->assertSee('Dashboard');
    $url = PortalBillResource::getUrl(panel: 'vendor');
    $credits = PortalVendorCreditResource::getUrl(panel: 'vendor');
    expect(PortalBillResource::canCreate())->toBeFalse()
        ->and(PortalBillResource::canEdit($bill))->toBeFalse()
        ->and(PortalBillResource::canDelete($bill))->toBeFalse()
        ->and(PortalVendorCreditResource::canCreate())->toBeFalse()
        ->and(PortalVendorCreditResource::canEdit($credit))->toBeFalse()
        ->and(PortalVendorCreditResource::canDelete($credit))->toBeFalse();
    $this->get($url)->assertOk()->assertSee($bill->bill_number)->assertSee($paid->bill_number)->assertDontSee($foreign->bill_number);
    $this->get($credits)->assertOk()->assertSee('13.49')->assertDontSee('899.31');
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant(null);
    $details = Livewire::test(ListPortalBills::class)->assertCanSeeTableRecords([$bill, $paid])->assertCanNotSeeTableRecords([$foreign])
        ->assertActionVisible(TestAction::make('details')->table($bill))
        ->mountAction(TestAction::make('details')->table($bill))->assertActionMounted(TestAction::make('details')->table($bill));
    $page = $details->instance();
    $schema = $page->getSchema($page->getMountedActionSchemaName());
    expect($page->getMountedAction()->getModalHeading())->toBe('Bill details')
        ->and($page->getMountedAction()->getModalSubmitAction())->toBeNull()
        ->and($schema->getComponent('bill_number')->getState())->toBe($bill->bill_number)
        ->and($schema->getComponent('amount_paid')->getState())->toBe('11.04')
        ->and($schema->getComponent('payment_status')->getState())->toBe('partial');
    Livewire::withoutLazyLoading()->test(VendorBalance::class)->assertSee('Open bill total')
        ->assertSee('52.17')->assertDontSee('99.41')->assertDontSee('998.27');

    session()->flush();
    Auth::forgetGuards();
    $this->actingAs($other, 'vendor');
    $this->get($url)->assertOk()->assertSee($foreign->bill_number)->assertDontSee($bill->bill_number);
    $this->get($credits)->assertOk()->assertSee('899.31')->assertDontSee('13.49');
    expect($bill->fresh()->journalEntry->is_posted)->toBeTrue()->and(portalFinancialSnapshot())->toEqual($before)
        ->and($credit->fresh()->amount_remaining)->toBe('13.49')->and($outsideCredit->fresh()->amount_remaining)->toBe('899.31');
});

it('renders empty invoice bill and credit histories for their signed-in guards', function (): void {
    $customer = Customer::factory()->create(['password' => str()->random(24)]);
    $vendor = Vendor::factory()->create(['password' => str()->random(24)]);
    $this->actingAs($customer, 'customer');
    $this->get(PortalInvoiceResource::getUrl(panel: 'customer'))->assertOk()->assertSee('No invoices yet');
    $this->actingAs($vendor, 'vendor');
    $this->get(PortalBillResource::getUrl(panel: 'vendor'))->assertOk()->assertSee('No bills yet');
    $this->get(PortalVendorCreditResource::getUrl(panel: 'vendor'))->assertOk()->assertSee('No credits yet');
    expect(Invoice::count())->toBe(0)->and(Bill::count())->toBe(0)->and(JournalEntry::count())->toBe(0);
});

it('preserves the staff role check and downloads the same PDF through the staff invoice table', function (): void {
    $staff = portalOwner();
    $team = Team::query()->findOrFail($staff->current_team_id);
    $customer = Customer::factory()->create(['password' => str()->random(24), 'team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_number' => 'PORTAL-STAFF-INVOICE', 'total_amount' => '55.07']);
    $this->actingAs($staff, 'web');
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    expect(Gate::allows('viewHorizon'))->toBeFalse();
    $before = portalFinancialSnapshot();
    Livewire::test(ListInvoices::class)->assertCanSeeTableRecords([$invoice])
        ->callAction(TestAction::make('download')->table($invoice))->assertFileDownloaded('invoice_PORTAL-STAFF-INVOICE.pdf');

    $previous = getPermissionsTeamId();
    setPermissionsTeamId($team->getKey());
    try {
        Role::findOrCreate('super_admin', 'web');
        $staff->assignRole('super_admin');
        expect(Gate::forUser($staff)->allows('viewHorizon'))->toBeTrue();
    } finally {
        setPermissionsTeamId($previous);
    }
    expect(portalFinancialSnapshot())->toEqual($before);
});

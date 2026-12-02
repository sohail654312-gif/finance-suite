<?php

declare(strict_types=1);

use App\Filament\App\Resources\Bills\Pages\CreateBill;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BillPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 6, 2)->startOfDay());
    $owner = User::factory()->create();
    $this->billUiTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->billUiOwner = $owner->fresh();
    $this->actingAs($this->billUiOwner);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->billUiTeam);
    $this->billUiVendor = Vendor::factory()->create(['team_id' => $this->billUiTeam->getKey()]);
    $this->billUiExpense = Account::where('team_id', $this->billUiTeam->getKey())->where('account_number', 5100)->sole();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
});

function nativeBillFormData(Vendor $vendor, Account $account): array
{
    return ['vendor_id' => $vendor->getKey(), 'bill_date' => '2026-06-01', 'due_date' => '2026-07-01', 'status' => 'draft',
        'items' => [['account_id' => $account->getKey(), 'description' => 'Actual form supplier service', 'quantity' => 1, 'unit_price' => '60.15']]];
}

it('creates approves posts and records a real supplier payment through existing bill screens', function (): void {
    Http::fake();
    Livewire::test(CreateBill::class)->fillForm(nativeBillFormData($this->billUiVendor, $this->billUiExpense))
        ->call('create')->assertHasNoFormErrors();
    $bill = Bill::sole();
    expect($bill->team_id)->toBe($this->billUiTeam->getKey())->and($bill->total_amount)->toBe('60.15')
        ->and($bill->items()->count())->toBe(1)->and($bill->journal_entry_id)->toBeNull();
    Livewire::test(ListBills::class)->callTableAction('submitForApproval', $bill)->assertHasNoActionErrors();
    expect($bill->fresh()->approval_status)->toBe('approved')->and($bill->fresh()->status)->toBe('open');
    Livewire::test(ListBills::class)->callTableAction('postToLedger', $bill)->assertHasNoActionErrors();
    expect($bill->fresh()->journal_entry_id)->not->toBeNull();
    Livewire::test(ListBills::class)->callTableAction('recordPaymentAndPost', $bill, data: [
        'payment_date' => '2026-06-02', 'amount' => '40.00', 'payment_method' => 'bank_transfer', 'reference_number' => 'PAID-EXTERNALLY',
    ])->assertHasNoActionErrors();
    expect(BillPayment::sole()->journalEntry->is_posted)->toBeTrue()
        ->and($bill->fresh()->amount_due)->toBe('20.15')->and(JournalEntry::where('is_posted', true)->count())->toBe(2);
    Livewire::test(EditBill::class, ['record' => $bill->getRouteKey()])->fillForm(['notes' => 'Reviewed source evidence'])
        ->call('save')->assertHasNoFormErrors();
    expect($bill->fresh()->notes)->toBe('Reviewed source evidence')->and($bill->items()->sole()->amount)->toBe('60.15');
    Http::assertNothingSent();
});

it('filters posted bills out of real bulk deletion and hides foreign bill records', function (): void {
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->getKey(), 'vendor_id' => $this->billUiVendor->getKey(), 'status' => 'open']);
    $bill->items()->create(['account_id' => $this->billUiExpense->getKey(), 'description' => 'Posted item', 'quantity' => 1, 'unit_price' => '60.15']);
    app(BillPostingService::class)->post($bill->refresh());
    $draft = Bill::factory()->create(['team_id' => $this->billUiTeam->getKey(), 'vendor_id' => $this->billUiVendor->getKey()]);
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $foreignVendor = Vendor::factory()->create(['team_id' => $other->getKey()]);
    $foreign = Bill::factory()->create(['team_id' => $other->getKey(), 'vendor_id' => $foreignVendor->getKey()]);
    Livewire::test(ListBills::class)->assertCanNotSeeTableRecords([$foreign])
        ->selectTableRecords([$bill, $draft])->callAction(TestAction::make('delete')->table()->bulk());
    expect($draft->fresh()->trashed())->toBeTrue()->and($bill->fresh()->trashed())->toBeFalse();
    Livewire::test(EditBill::class, ['record' => $foreign->getRouteKey()])->assertNotFound();
    Livewire::test(CreateBill::class)->fillForm(nativeBillFormData($foreignVendor, $this->billUiExpense))
        ->call('create')->assertHasFormErrors(['vendor_id']);
});

it('rolls back an overpayment from the actual payment action without leaving a cash row or journal', function (): void {
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->getKey(), 'vendor_id' => $this->billUiVendor->getKey(), 'status' => 'open']);
    $bill->items()->create(['account_id' => $this->billUiExpense->getKey(), 'description' => 'Posted item', 'quantity' => 1, 'unit_price' => '60.15']);
    app(BillPostingService::class)->post($bill->refresh());
    Livewire::test(ListBills::class)->callTableAction('recordPaymentAndPost', $bill, data: [
        'payment_date' => '2026-06-02', 'amount' => '60.16', 'payment_method' => 'cash',
    ]);
    expect(BillPayment::count())->toBe(0)->and(JournalEntry::count())->toBe(1)->and($bill->fresh()->amount_due)->toBe('60.15');
});

it('returns independently derived control balances through the scoped reporting API', function (): void {
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->getKey(), 'vendor_id' => $this->billUiVendor->getKey(), 'status' => 'open']);
    $bill->items()->create(['account_id' => $this->billUiExpense->getKey(), 'description' => 'Posted item', 'quantity' => 1, 'unit_price' => '60.15']);
    app(BillPostingService::class)->post($bill->refresh());
    Sanctum::actingAs($this->billUiOwner, ['general-ledger:read']);
    $this->getJson('/api/v1/general-ledger/controls?as_of=2026-06-02')->assertSuccessful()
        ->assertJsonPath('payables.ledger_balance', '60.15')->assertJsonPath('payables.posted_source_balance', '60.15')
        ->assertJsonPath('payables.variance', '0.00')->assertJsonPath('balances_agree', true);
    $this->getJson('/api/v1/general-ledger/controls?as_of=2026-02-30')->assertUnprocessable();
    $this->getJson('/api/v1/general-ledger/controls?control_balance=999')->assertUnprocessable();
    $this->getJson('/api/v1/general-ledger/controls?team_id=999')->assertUnprocessable();
    Sanctum::actingAs($this->billUiOwner, ['invoices:read']);
    $this->getJson('/api/v1/general-ledger/controls')->assertForbidden();
    Sanctum::actingAs($this->billUiOwner, ['general-ledger:read']);
    DB::table('users')->where('id', $this->billUiOwner->getKey())->update(['current_team_id' => null]);
    $this->getJson('/api/v1/general-ledger/controls')->assertForbidden();
    expect(JournalEntry::count())->toBe(1);
});

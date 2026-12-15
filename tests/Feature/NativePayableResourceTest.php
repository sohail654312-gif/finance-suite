<?php

declare(strict_types=1);

use App\Filament\App\Resources\Bills\Pages\CreateBill;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Filament\App\Resources\Bills\RelationManagers\PaymentsRelationManager;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalService;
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

it('labels bill and payment amounts from scoped currency evidence without changing cents', function (string $code, ?string $controlCode): void {
    $currency = Currency::factory()->create(['code' => $code, 'is_default' => false]);
    $reporting = Currency::factory()->create(['code' => 'USD', 'is_default' => true]);
    $this->billUiTeam->update(['accounting_setup' => ['currency' => $code]]);
    Account::query()->where('team_id', $this->billUiTeam->getKey())->update(['currency_id' => $currency->getKey()]);
    if ($controlCode !== $code) {
        Account::query()->where('team_id', $this->billUiTeam->getKey())->where('account_number', 2000)
            ->update(['currency_id' => $controlCode === null ? null : $reporting->getKey()]);
    }

    Livewire::test(CreateBill::class)->fillForm(nativeBillFormData($this->billUiVendor, $this->billUiExpense))
        ->call('create')->assertHasNoFormErrors();
    $bill = Bill::sole();
    Livewire::test(ListBills::class)->assertSee($code.' 60.15')->assertDontSee('USD 60.15')
        ->callTableAction('submitForApproval', $bill)->callTableAction('postToLedger', $bill)->assertHasNoActionErrors();
    expect($bill->refresh()->journal_entry_id)->not->toBeNull();

    $this->billUiTeam->update(['accounting_setup' => ['currency' => 'USD']]);
    Livewire::test(ListBills::class)->callTableAction('recordPaymentAndPost', $bill, data: [
        'payment_date' => '2026-06-02', 'amount' => '40.01', 'payment_method' => 'cash', 'reference_number' => 'SYNTHETIC-CENTS',
    ])->assertHasNoActionErrors();
    $expectedTotal = $controlCode === $code ? $code.' 60.15' : '60.15 (currency unknown)';
    $expectedPaid = $controlCode === $code ? $code.' 40.01' : '40.01 (currency unknown)';
    $bill->refresh();
    Livewire::test(ListBills::class)->assertSee($expectedTotal)->assertSee($expectedPaid)->assertDontSee('USD 40.01');
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $bill, 'pageClass' => EditBill::class])
        ->assertSee($expectedPaid);
    expect($bill->total_amount)->toBe('60.15')->and($bill->amount_paid)->toBe('40.01')->and($bill->amount_due)->toBe('20.14');

    $other = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($other);
    $this->actingAs($other->fresh());
    Livewire::test(ListBills::class)->assertCanNotSeeTableRecords([$bill])->assertDontSee($expectedTotal)->assertDontSee($expectedPaid);
    expect($bill->fresh()->amount_due)->toBe('20.14')->and(JournalEntry::query()->where('is_posted', true)->count())->toBe(2);
})->with([
    'PKR accounts' => ['PKR', 'PKR'],
    'euro accounts' => ['EUR', 'EUR'],
    'missing control-account currency' => ['PKR', null],
    'conflicting control-account currency' => ['EUR', 'USD'],
]);

it('shows unknown currency for unposted bills without a configured currency', function (): void {
    Currency::factory()->create(['code' => 'USD', 'is_default' => true]);
    Livewire::test(CreateBill::class)->fillForm(nativeBillFormData($this->billUiVendor, $this->billUiExpense))
        ->call('create')->assertHasNoFormErrors();
    Livewire::test(ListBills::class)->assertSee('60.15 (currency unknown)')->assertDontSee('USD 60.15');
});

it('keeps a historical bill currency neutral while its dated posted control still reconciles', function (): void {
    Http::preventStrayRequests();
    $pkr = Currency::factory()->create(['code' => 'PKR', 'is_default' => false]);
    $this->billUiTeam->update(['accounting_setup' => ['currency' => 'PKR']]);
    Account::query()->where('team_id', $this->billUiTeam->getKey())->update(['currency_id' => $pkr->getKey()]);
    $payable = Account::query()->where('team_id', $this->billUiTeam->getKey())->where('account_number', 2000)->sole();
    $bill = Bill::factory()->create([
        'team_id' => $this->billUiTeam->getKey(), 'vendor_id' => $this->billUiVendor->getKey(), 'status' => 'open',
        'bill_date' => '2026-06-01', 'total_amount' => '27.43',
    ]);
    $journal = JournalEntry::factory()->create([
        'team_id' => $this->billUiTeam->getKey(), 'user_id' => $this->billUiOwner->getKey(),
        'entry_date' => '2026-06-02', 'reference_number' => 'LEGACY-DOCUMENT-REFERENCE',
    ]);
    $journal->lines()->createMany([
        ['account_id' => $this->billUiExpense->getKey(), 'debit_amount' => '27.43', 'credit_amount' => '0.00'],
        ['account_id' => $payable->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '27.43'],
    ]);
    $journal->post();
    DB::table('bills')->where('bill_id', $bill->getKey())->update(['journal_entry_id' => $journal->getKey()]);
    $source = $bill->fresh()->getRawOriginal();
    $posted = $journal->fresh()->load('lines')->toArray();
    $expected = $journal->lines()->where('account_id', $payable->getKey())->sole()->credit_amount;

    Livewire::test(ListBills::class)->assertCanSeeTableRecords([$bill])->assertSee('27.43 (currency unknown)')
        ->assertDontSee('PKR 27.43')->assertDontSee('USD 27.43');
    Sanctum::actingAs($this->billUiOwner, ['general-ledger:read']);
    $endpoint = '/api/v1/general-ledger/controls?as_of=';
    $this->getJson($endpoint.'2026-06-01')->assertOk()
        ->assertJsonPath('payables.ledger_balance', '0.00')->assertJsonPath('payables.posted_source_balance', '0.00');
    $this->getJson($endpoint.'2026-06-02')->assertOk()
        ->assertJsonPath('payables.ledger_balance', $expected)->assertJsonPath('payables.posted_source_balance', '27.43')
        ->assertJsonPath('payables.variance', '0.00');
    expect($bill->fresh()->getRawOriginal())->toBe($source)
        ->and($journal->fresh()->load('lines')->toArray())->toBe($posted)->and(BillPayment::count())->toBe(0);
});

it('keeps the bill draft unchanged when submitting for review does not complete', function (): void {
    Http::preventStrayRequests();
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->id, 'vendor_id' => $this->billUiVendor->getKey(),
        'status' => 'draft', 'approval_status' => 'pending']);
    $before = $bill->fresh()->getRawOriginal();
    $this->mock(ApprovalService::class, function ($service): void {
        $service->shouldReceive('submit')->once()->andThrow(new RuntimeException('Synthetic approval service unavailable'));
    });

    Livewire::test(ListBills::class)->callAction(TestAction::make('submitForApproval')->table($bill))
        ->assertNotified('Cannot submit bill');
    expect($bill->fresh()->getRawOriginal())->toBe($before)
        ->and($bill->approvalRequest()->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('shows a refused payable posting without silently guessing a cash summary or tax treatment', function (string $issue): void {
    Http::preventStrayRequests();
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->id, 'vendor_id' => $this->billUiVendor->getKey(), 'status' => 'open']);
    $bill->items()->create(['account_id' => $this->billUiExpense->getKey(), 'description' => 'Synthetic supplier item', 'quantity' => 1, 'unit_price' => '60.15']);
    $bill->refresh()->forceFill(match ($issue) {
        'cash summary' => ['amount_paid' => '5.00'],
        'tax amount' => ['tax_amount' => '2.00'],
        'source total' => ['total_amount' => '60.16'],
    })->save();
    $before = $bill->fresh()->getRawOriginal();
    $entries = JournalEntry::count();
    $balances = Account::where('team_id', $this->billUiTeam->id)->orderBy('id')->pluck('balance', 'id')->all();

    Livewire::test(ListBills::class)->callAction(TestAction::make('postToLedger')->table($bill))
        ->assertNotified('Cannot post bill');
    expect($bill->fresh()->getRawOriginal())->toBe($before)
        ->and(BillPayment::count())->toBe(0)
        ->and(JournalEntry::count())->toBe($entries)
        ->and(Account::where('team_id', $this->billUiTeam->id)->orderBy('id')->pluck('balance', 'id')->all())->toBe($balances);
    Http::assertNothingSent();
})->with(['cash summary', 'tax amount', 'source total']);

it('opens an approved draft payable without posting or sending a payment', function (): void {
    Http::preventStrayRequests();
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->id, 'vendor_id' => $this->billUiVendor->getKey(),
        'status' => 'draft', 'approval_status' => 'pending', 'due_date' => '2026-07-01']);
    $bill->approve();
    expect($bill->fresh()->status)->toBe('open')
        ->and($bill->fresh()->approval_status)->toBe('approved')
        ->and($bill->fresh()->journal_entry_id)->toBeNull()
        ->and(BillPayment::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps synthetic bill details intact and shows a native form error if a normal save receives an accounting refusal', function (): void {
    $vendor = Vendor::factory()->create(['team_id' => $this->billUiTeam->getKey()]);
    $bill = Bill::factory()->create(['team_id' => $this->billUiTeam->getKey(), 'vendor_id' => $vendor->getKey(),
        'status' => 'draft', 'total_amount' => '0.00', 'reference_number' => 'SYNTHETIC-ORIGINAL']);
    $before = $bill->fresh()->getRawOriginal();
    Bill::updating(static function (Bill $row): void {
        if ($row->reference_number === 'SYNTHETIC-PENDING') {
            throw new DomainException('The draft supporting record changed during this synthetic save.');
        }
    });

    Livewire::test(EditBill::class, ['record' => $bill->getRouteKey()])
        ->set('data.reference_number', 'SYNTHETIC-PENDING')->call('save')->assertHasFormErrors(['items']);
    expect($bill->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
});

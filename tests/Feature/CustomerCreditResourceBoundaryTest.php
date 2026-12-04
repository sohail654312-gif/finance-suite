<?php

declare(strict_types=1);

use App\Filament\App\Resources\CreditMemos\CreditMemoResource;
use App\Filament\App\Resources\CreditMemos\Pages\CreateCreditMemo;
use App\Filament\App\Resources\CreditMemos\Pages\EditCreditMemo;
use App\Filament\App\Resources\CreditMemos\Pages\ListCreditMemos;
use App\Filament\App\Resources\Customers\CustomerResource;
use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Customers\Pages\EditCustomer;
use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Models\CreditMemo;
use App\Models\CreditMemoApplication;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\TeamManagementService;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->customerCreditTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // Match the actual app panel: it has no configured tenant route.
    Filament::setTenant(null);
    $this->customerCreditCustomer = Customer::factory()->create([
        'team_id' => $this->customerCreditTeam->getKey(), 'customer_phone' => '15550123456',
    ]);
    $this->customerCreditInvoice = Invoice::factory()->create([
        'team_id' => $this->customerCreditTeam->getKey(), 'customer_id' => $this->customerCreditCustomer->getKey(), 'total_amount' => '100.00',
    ]);
    $this->customerCreditMemo = CreditMemo::create([
        'team_id' => $this->customerCreditTeam->getKey(), 'customer_id' => $this->customerCreditCustomer->getKey(),
        'invoice_id' => $this->customerCreditInvoice->getKey(), 'credit_memo_date' => '2026-11-01', 'total_amount' => '100.00', 'status' => 'open',
    ]);
    $this->customerCreditMemo->items()->create(['description' => 'Original credit', 'quantity' => 1, 'unit_price' => '100.00']);
    $this->customerCreditMemo->refresh()->applyToInvoice($this->customerCreditInvoice->getKey(), '40.00');
});

it('retains the customer with applied history and permits ordinary contact edits without inventing an archive state', function (): void {
    $hold = $this->customerCreditCustomer->fresh()->credit_hold;
    expect(CustomerResource::canDelete($this->customerCreditCustomer))->toBeFalse();
    Livewire::test(EditCustomer::class, ['record' => $this->customerCreditCustomer->getRouteKey()])
        ->assertOk()->assertActionHidden('delete')
        ->fillForm(['customer_city' => 'Reviewed city'])->call('save')->assertHasNoFormErrors();
    expect($this->customerCreditCustomer->fresh()->customer_city)->toBe('Reviewed city')
        ->and($this->customerCreditCustomer->fresh()->credit_hold)->toBe($hold)
        ->and(CreditMemoApplication::sole()->amount_applied)->toBe('40.00');
});

it('retains authorized single deletion for an unrelated customer', function (): void {
    $customer = Customer::factory()->create(['team_id' => $this->customerCreditTeam->getKey(), 'customer_phone' => '15550123457']);
    Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
        ->assertOk()->assertActionVisible('delete')->callAction('delete')->assertHasNoActionErrors();
    expect($customer->fresh())->toBeNull()->and($this->customerCreditCustomer->fresh())->not->toBeNull();
});

it('filters protected customers out of a real mixed bulk delete selection', function (): void {
    $customer = Customer::factory()->create(['team_id' => $this->customerCreditTeam->getKey()]);
    Livewire::test(ListCustomers::class)->assertOk()
        ->selectTableRecords([$this->customerCreditCustomer, $customer])
        ->callAction(TestAction::make('delete')->table()->bulk());
    expect($customer->fresh())->toBeNull()
        ->and($this->customerCreditCustomer->fresh())->not->toBeNull()
        ->and(CreditMemoApplication::sole()->amount_applied)->toBe('40.00');
});

it('filters allocated memos out of a real mixed bulk delete selection', function (): void {
    $draft = CreditMemo::create(['team_id' => $this->customerCreditTeam->getKey(),
        'customer_id' => $this->customerCreditCustomer->getKey(), 'credit_memo_date' => '2026-11-02', 'status' => 'draft']);
    Livewire::test(ListCreditMemos::class)->assertOk()
        ->selectTableRecords([$this->customerCreditMemo, $draft])
        ->callAction(TestAction::make('delete')->table()->bulk());
    expect($draft->fresh()->trashed())->toBeTrue()
        ->and(CreditMemo::whereKey($draft->getKey())->exists())->toBeFalse()
        ->and($this->customerCreditMemo->fresh())->not->toBeNull()
        ->and(CreditMemoApplication::count())->toBe(1);
});

it('creates an owned customer and a real draft credit with its first line through the app forms', function (): void {
    Livewire::test(CreateCustomer::class)->fillForm([
        'customer_name' => 'New owned customer', 'customer_last_name' => 'Fixture',
        'customer_phone' => '15550123458', 'customer_email' => 'owned-customer@example.test',
        'customer_address' => '12 Fixture Road', 'customer_city' => 'Karachi',
    ])->call('create')->assertHasNoFormErrors();
    expect(Customer::where('customer_name', 'New owned customer')->sole()->team_id)->toBe($this->customerCreditTeam->getKey());

    Livewire::test(CreateCreditMemo::class)->fillForm([
        'customer_id' => $this->customerCreditCustomer->getKey(), 'invoice_id' => $this->customerCreditInvoice->getKey(),
        'credit_memo_date' => '2026-11-02', 'status' => 'draft',
        'items' => [['description' => 'Actual first line', 'quantity' => 1, 'unit_price' => '12.34']],
    ])->call('create')->assertHasNoFormErrors();
    $draft = CreditMemo::whereKeyNot($this->customerCreditMemo->getKey())->sole();
    expect($draft->team_id)->toBe($this->customerCreditTeam->getKey())
        ->and($draft->total_amount)->toBe('12.34')->and($draft->status)->toBe('draft')
        ->and($draft->items()->sole()->amount)->toBe('12.34');
});

it('validates required customer fields before attempting persistence', function (string $field): void {
    $data = [
        'customer_name' => 'Incomplete customer', 'customer_last_name' => 'Fixture',
        'customer_phone' => '15550123458', 'customer_email' => 'incomplete@example.test',
        'customer_address' => '12 Fixture Road', 'customer_city' => 'Karachi',
    ];
    $data[$field] = null;
    Livewire::test(CreateCustomer::class)->fillForm($data)->call('create')
        ->assertHasFormErrors([$field => 'required']);
    expect(Customer::count())->toBe(1);
})->with(['customer_name', 'customer_last_name', 'customer_address', 'customer_email', 'customer_phone', 'customer_city']);

it('validates duplicate customer contact fields before attempting persistence', function (string $field): void {
    $data = [
        'customer_name' => 'Duplicate customer', 'customer_last_name' => 'Fixture',
        'customer_phone' => '15550123458', 'customer_email' => 'duplicate@example.test',
        'customer_address' => '12 Fixture Road', 'customer_city' => 'Karachi',
    ];
    $data[$field] = $this->customerCreditCustomer->{$field};
    Livewire::test(CreateCustomer::class)->fillForm($data)->call('create')
        ->assertHasFormErrors([$field => 'unique']);
    expect(Customer::count())->toBe(1);
})->with(['customer_email', 'customer_phone']);

it('rejects forged foreign references through the actual create form', function (string $field): void {
    $foreign = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $customer = Customer::factory()->create(['team_id' => $foreign->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $foreign->getKey(), 'customer_id' => $customer->getKey()]);
    $data = ['customer_id' => $this->customerCreditCustomer->getKey(), 'invoice_id' => $this->customerCreditInvoice->getKey(),
        'credit_memo_date' => '2026-11-02', 'status' => 'draft',
        'items' => [['description' => 'Rejected foreign source', 'quantity' => 1, 'unit_price' => '10.00']]];
    $data[$field] = $field === 'customer_id' ? $customer->getKey() : $invoice->getKey();
    Livewire::test(CreateCreditMemo::class)->fillForm($data)->call('create')->assertHasFormErrors([$field]);
    expect(CreditMemo::count())->toBe(1)->and(CreditMemoApplication::count())->toBe(1);
})->with(['customer_id', 'invoice_id']);

it('rejects a same-team invoice belonging to a different customer', function (): void {
    $customer = Customer::factory()->create(['team_id' => $this->customerCreditTeam->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $this->customerCreditTeam->getKey(), 'customer_id' => $customer->getKey()]);
    Livewire::test(CreateCreditMemo::class)->fillForm([
        'customer_id' => $this->customerCreditCustomer->getKey(), 'invoice_id' => $invoice->getKey(),
        'credit_memo_date' => '2026-11-02', 'status' => 'draft',
        'items' => [['description' => 'Rejected customer link', 'quantity' => 1, 'unit_price' => '10.00']],
    ])->call('create')->assertHasFormErrors(['invoice_id']);
    expect(CreditMemo::count())->toBe(1);
});

it('rolls back a form line reduction below applied credits and returns validation feedback', function (): void {
    $snapshot = $this->customerCreditMemo->fresh()->getRawOriginal();
    $screen = Livewire::test(EditCreditMemo::class, ['record' => $this->customerCreditMemo->getRouteKey()])->assertOk();
    $items = $screen->get('data.items');
    expect($items)->toHaveCount(1);
    $items[array_key_first($items)]['unit_price'] = '10.00';
    $screen->fillForm(['items' => $items, 'notes' => 'Rejected reduction'])->call('save')->assertHasFormErrors(['items']);
    expect($this->customerCreditMemo->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($this->customerCreditMemo->items()->sole()->unit_price)->toBe('100.00')
        ->and(CreditMemoApplication::sole()->amount_applied)->toBe('40.00');
});

it('saves ordinary memo notes while retaining disabled source fields and application history', function (): void {
    Livewire::test(EditCreditMemo::class, ['record' => $this->customerCreditMemo->getRouteKey()])
        ->assertOk()->fillForm(['notes' => 'Reviewed credit evidence'])->call('save')->assertHasNoFormErrors();
    expect($this->customerCreditMemo->fresh()->notes)->toBe('Reviewed credit evidence')
        ->and($this->customerCreditMemo->fresh()->customer_id)->toBe($this->customerCreditCustomer->getKey())
        ->and($this->customerCreditMemo->fresh()->amount_applied)->toBe('40.00');
});

it('does not list or resolve another team records without an app tenant route', function (): void {
    $foreign = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $customer = Customer::factory()->create(['team_id' => $foreign->getKey()]);
    $memo = CreditMemo::create(['team_id' => $foreign->getKey(), 'customer_id' => $customer->getKey(), 'credit_memo_date' => '2026-11-02']);
    Livewire::test(ListCustomers::class)->assertCanSeeTableRecords([$this->customerCreditCustomer])->assertCanNotSeeTableRecords([$customer]);
    Livewire::test(ListCreditMemos::class)->assertCanSeeTableRecords([$this->customerCreditMemo])->assertCanNotSeeTableRecords([$memo]);
    Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])->assertNotFound();
    Livewire::test(EditCreditMemo::class, ['record' => $memo->getRouteKey()])->assertNotFound();
});

it('rechecks persisted accounting role and membership when saving a previously mounted page', function (string $change): void {
    $member = User::factory()->create();
    $this->customerCreditTeam->users()->attach($member, ['role' => 'accountant']);
    $member->forceFill(['current_team_id' => $this->customerCreditTeam->getKey()])->save();
    $member->load(['currentTeam', 'teams']);
    $this->actingAs($member);
    $screen = Livewire::test(EditCreditMemo::class, ['record' => $this->customerCreditMemo->getRouteKey()])
        ->assertOk()->fillForm(['notes' => 'Rejected cached authority']);
    if ($change === 'revoked') {
        $this->customerCreditTeam->users()->detach($member);
    } else {
        $this->customerCreditTeam->users()->updateExistingPivot($member->getKey(), ['role' => 'viewer']);
    }
    expect(PersistedTeamAccess::selectedTeamId(write: true))->toBeNull()
        ->and(CreditMemoResource::canEdit($this->customerCreditMemo))->toBeFalse();
    $screen->call('save');
    if ($change === 'revoked') {
        $screen->assertNotFound();
    } else {
        $screen->assertForbidden();
    }
    expect($this->customerCreditMemo->fresh()->notes)->toBeNull();
})->with(['revoked', 'downgraded']);

it('fails closed without authenticated persisted team selection', function (bool $anonymous): void {
    if ($anonymous) {
        auth()->logout();
    } else {
        $identity = auth()->user();
        $identity->load('currentTeam');
        User::query()->whereKey($identity->getKey())->update(['current_team_id' => null]);
        expect($identity->current_team_id)->toBe($this->customerCreditTeam->getKey());
    }
    expect(PersistedTeamAccess::selectedTeamId())->toBeNull()
        ->and(PersistedTeamAccess::selectedTeamId(write: true))->toBeNull()
        ->and(CustomerResource::getEloquentQuery()->count())->toBe(0)
        ->and(CreditMemoResource::getEloquentQuery()->count())->toBe(0);
    Livewire::test(CreateCustomer::class)->assertForbidden();
    Livewire::test(CreateCreditMemo::class)->assertForbidden();
    expect(CreditMemo::count())->toBe(1)->and(Customer::count())->toBe(1);
})->with([false, true]);

<?php

declare(strict_types=1);

use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Filament\App\Resources\JournalEntries\Pages\EditJournalEntry;
use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalService;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->owner = $owner->fresh();
    $this->actingAs($this->owner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->team);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->team);
    $this->travelTo(new DateTimeImmutable('2026-12-15T00:00:00Z'));
});

it('shows pending invoice denial, posts after review and reverses an unpaid invoice without editing its original journal', function (): void {
    Notification::fake();
    $teamId = $this->team->getKey();
    $customer = Customer::factory()->create(['team_id' => $teamId]);
    $invoice = Invoice::factory()->create(['team_id' => $teamId, 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-12-04', 'total_amount' => '63.19', 'payment_status' => 'pending']);
    $reviewer = User::factory()->create(['current_team_id' => $teamId]);
    $this->team->users()->attach($reviewer, ['role' => 'accountant']);
    $originalPermissionTeam = getPermissionsTeamId();
    setPermissionsTeamId($teamId);
    try {
        Role::findOrCreate('manager', 'web');
        $reviewer->assignRole('manager');
    } finally {
        setPermissionsTeamId($originalPermissionTeam);
    }
    ApprovalRule::query()->create(['team_id' => $teamId, 'approvable_type' => 'Invoice', 'min_amount' => '0.00',
        'steps' => ['manager'], 'is_active' => true]);
    Livewire::test(ListInvoices::class)->callTableAction('submitForApproval', $invoice)->assertNotified('Approval submission processed')
        ->callTableAction('postToLedger', $invoice)->assertNotified('Cannot post invoice');
    expect(JournalEntry::count())->toBe(0)->and($invoice->fresh()->journal_entry_id)->toBeNull();

    app(ApprovalService::class)->approve($invoice->approvalRequest()->sole()->steps()->sole(), $reviewer);
    Livewire::test(ListInvoices::class)->callTableAction('postToLedger', $invoice->fresh())->assertHasNoActionErrors();
    $original = $invoice->fresh()->journalEntry;
    $originalWithLines = $original->load('lines')->toArray();
    expect($original->is_posted)->toBeTrue()->and($original->isBalanced())->toBeTrue();
    Livewire::test(ListInvoices::class)->callTableAction('unpost', $invoice->fresh())->assertNotified('Unposted from ledger.');
    $reversal = $original->reversal()->sole();
    expect($reversal->is_posted)->toBeTrue()->and($reversal->isBalanced())->toBeTrue()
        ->and($original->fresh()->load('lines')->toArray())->toBe($originalWithLines)
        ->and($invoice->fresh()->journal_entry_id)->toBeNull()
        ->and(Account::query()->where('team_id', $teamId)->where('account_number', 1100)->sole()->balance)->toBe('0.00');
});

it('explains why an invoice with a posted receipt cannot be reversed from its table', function (): void {
    $customer = Customer::factory()->create(['team_id' => $this->team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $this->team->getKey(), 'customer_id' => $customer->getKey(),
        'total_amount' => '63.19', 'invoice_date' => '2026-12-04']);
    app(InvoicePostingService::class)->post($invoice);
    $payment = Payment::create(['team_id' => $this->team->getKey(), 'invoice_id' => $invoice->getKey(),
        'payment_amount' => '13.10', 'payment_date' => '2026-12-06']);
    app(PaymentPostingService::class)->post($payment);
    $ledger = fn (): array => JournalEntry::query()->with('lines')->orderBy('id')->get()->toArray();
    $before = $ledger();
    Livewire::test(ListInvoices::class)->callTableAction('unpost', $invoice->fresh())->assertNotified('Cannot unpost invoice');
    expect($ledger())->toBe($before)->and($payment->fresh()->journalEntry->is_posted)->toBeTrue();
});

it('rejects an unbalanced draft edit before saving and accepts a balanced ordinary edit', function (): void {
    $cash = Account::where('team_id', $this->team->getKey())->where('account_number', 1000)->sole();
    $equity = Account::where('team_id', $this->team->getKey())->where('account_number', 3000)->sole();
    $journal = JournalEntry::factory()->create(['team_id' => $this->team->getKey(), 'user_id' => $this->owner->getKey(),
        'entry_date' => '2026-12-10', 'entry_type' => 'general', 'memo' => 'Unposted synthetic opening']);
    $journal->lines()->createMany([
        ['account_id' => $cash->getKey(), 'debit_amount' => '20.00', 'credit_amount' => '0.00'],
        ['account_id' => $equity->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '20.00'],
    ]);
    $before = $journal->fresh()->load('lines')->toArray();
    $edit = Livewire::test(EditJournalEntry::class, ['record' => $journal->getRouteKey()]);
    $lines = $journal->lines()->orderBy('id')->get()->map->only(['account_id', 'debit_amount', 'credit_amount'])->all();
    $unbalanced = $lines;
    $unbalanced[0]['debit_amount'] = '21.00';
    $edit->fillForm(['lines' => $unbalanced, 'memo' => 'Do not persist'])->call('save')->assertHasFormErrors(['lines']);
    expect($journal->fresh()->load('lines')->toArray())->toBe($before);
    $edit->fillForm(['lines' => $lines, 'memo' => 'Corrected draft reference'])->call('save')->assertHasNoFormErrors();
    expect($journal->fresh()->memo)->toBe('Corrected draft reference')->and($journal->fresh()->is_posted)->toBeFalse()
        ->and($journal->fresh()->isBalanced())->toBeTrue()->and($cash->fresh()->balance)->toBe('0.00');
});

it('reports expired and active customers drafts and unpaid overdue bills by their ordinary model filters', function (): void {
    $customer = Customer::factory()->create(['team_id' => $this->team->getKey()]);
    $estimate = fn (string $status, ?string $expiry): Estimate => Estimate::factory()->create(['team_id' => $this->team->getKey(),
        'customer_id' => $customer->getKey(), 'estimate_date' => '2026-12-01', 'status' => $status, 'expiration_date' => $expiry]);
    $expired = $estimate('sent', '2026-12-12');
    $current = $estimate('viewed', '2026-12-17');
    $noExpiry = $estimate('draft', null);
    $estimate('accepted', '2026-12-10');
    expect(Estimate::byCustomer($customer->getKey())->expired()->get()->modelKeys())->toBe([$expired->getKey()])
        ->and(Estimate::byCustomer($customer->getKey())->active()->orderBy('estimate_id')->get()->modelKeys())
        ->toBe([$current->getKey(), $noExpiry->getKey()]);

    $vendor = Vendor::factory()->create(['team_id' => $this->team->getKey()]);
    $bill = Bill::factory()->create(['team_id' => $this->team->getKey(), 'vendor_id' => $vendor->getKey(),
        'due_date' => '2026-12-12', 'status' => 'open', 'payment_status' => 'unpaid']);
    $future = Bill::factory()->create(['team_id' => $this->team->getKey(), 'vendor_id' => $vendor->getKey(),
        'due_date' => '2026-12-19', 'payment_status' => 'unpaid']);
    expect($bill->days_overdue)->toEqual(3)->and($bill->is_overdue)->toBeTrue()
        ->and($future->days_overdue)->toEqual(0)
        ->and(Bill::byVendor($vendor->getKey())->unpaid()->overdue()->get()->modelKeys())->toBe([$bill->getKey()])
        ->and(JournalEntry::count())->toBe(0);
});

it('keeps bills due today out of overdue totals until the next calendar day', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-15T15:30:00Z'));
    $vendor = Vendor::factory()->create(['team_id' => $this->team->getKey()]);
    $forDate = fn (string $date, string $payment): Bill => Bill::factory()->create([
        'team_id' => $this->team->getKey(), 'vendor_id' => $vendor->getKey(),
        'due_date' => $date, 'status' => $payment === 'paid' ? 'paid' : 'open',
        'payment_status' => $payment, 'total_amount' => '70.20',
        'amount_paid' => $payment === 'paid' ? '70.20' : '0.00',
    ]);
    $today = $forDate('2026-12-15', 'unpaid');
    $yesterday = $forDate('2026-12-14', 'unpaid');
    $paid = $forDate('2026-12-10', 'paid');

    expect($today->fresh()->days_overdue)->toBe(0)
        ->and($today->fresh()->status)->toBe('open')
        ->and($yesterday->fresh()->days_overdue)->toBe(1)
        ->and($yesterday->fresh()->status)->toBe('overdue')
        ->and($paid->fresh()->days_overdue)->toBe(0)
        ->and(Bill::byVendor($vendor->getKey())->overdue()->get()->modelKeys())->toBe([$yesterday->getKey()]);

    $this->travelTo(new DateTimeImmutable('2026-12-16T00:00:00Z'));
    expect($today->fresh()->days_overdue)->toBe(1)
        ->and(Bill::byVendor($vendor->getKey())->overdue()->orderBy('due_date')->get()->modelKeys())
        ->toBe([$yesterday->getKey(), $today->getKey()])
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves a cash record and bill when deletion is not an accounting correction', function (): void {
    $vendor = Vendor::factory()->create(['team_id' => $this->team->getKey()]);
    $bill = Bill::factory()->create(['team_id' => $this->team->getKey(), 'vendor_id' => $vendor->getKey(),
        'total_amount' => '70.20', 'status' => 'open', 'payment_status' => 'unpaid',
        'amount_paid' => '0.00', 'due_date' => '2026-12-19']);
    $payment = $bill->recordPayment(['payment_date' => '2026-12-15', 'amount' => '25.10', 'payment_method' => 'bank_transfer']);
    expect($bill->fresh()->amount_due)->toBe('45.10')
        ->and(fn () => $bill->delete())->toThrow(DomainException::class, 'cash settlement history')
        ->and($bill->fresh()->amount_due)->toBe('45.10')
        ->and($payment->fresh()->amount)->toBe('25.10')
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

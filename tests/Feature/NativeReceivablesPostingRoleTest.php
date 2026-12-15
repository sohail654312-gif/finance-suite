<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BillPostingService;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->postingOwner = User::factory()->create();
    $this->postingTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->postingOwner);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->postingTeam);
    $client = Customer::factory()->create(['team_id' => $this->postingTeam->id]);
    $this->postingInvoice = Invoice::factory()->create(['team_id' => $this->postingTeam->id, 'customer_id' => $client->id,
        'invoice_date' => '2026-12-01', 'total_amount' => '28.75']);
    $this->postingPayment = Payment::create(['team_id' => $this->postingTeam->id, 'invoice_id' => $this->postingInvoice->id,
        'payment_date' => '2026-12-02', 'payment_amount' => '28.75']);
});

it('requires a persisted accounting role at the entry to both receivables posting actions', function (): void {
    $viewer = User::factory()->create(['current_team_id' => $this->postingTeam->id]);
    $this->postingTeam->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());

    expect(fn () => app(InvoicePostingService::class)->post($this->postingInvoice))->toThrow(HttpException::class)
        ->and(fn () => app(PaymentPostingService::class)->post($this->postingPayment))->toThrow(HttpException::class)
        ->and($this->postingInvoice->fresh()->journal_entry_id)->toBeNull()
        ->and($this->postingPayment->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('retains a posted invoice and payment without reopening either as a new approval draft', function (): void {
    $this->actingAs($this->postingOwner->fresh());
    $invoice = app(InvoicePostingService::class)->post($this->postingInvoice);
    $payment = app(PaymentPostingService::class)->post($this->postingPayment);

    expect(fn () => app(InvoicePostingService::class)->submitJournalForApproval($this->postingInvoice))
        ->toThrow(RuntimeException::class, 'Invoice is already posted.')
        ->and(fn () => app(PaymentPostingService::class)->submitJournalForApproval($this->postingPayment))
        ->toThrow(RuntimeException::class, 'Payment is already posted.')
        ->and((int) $this->postingInvoice->fresh()->journal_entry_id)->toBe((int) $invoice->id)
        ->and((int) $this->postingPayment->fresh()->journal_entry_id)->toBe((int) $payment->id)
        ->and(JournalEntry::count())->toBe(2);
    Http::assertNothingSent();
});

it('does not make a supplier journal without an active accounts-payable control account', function (): void {
    $this->actingAs($this->postingOwner->fresh());
    $supplier = Vendor::factory()->create(['team_id' => $this->postingTeam->id]);
    $expense = Account::where('team_id', $this->postingTeam->id)->where('account_number', 5100)->sole();
    $bill = Bill::factory()->create(['team_id' => $this->postingTeam->id, 'vendor_id' => $supplier->getKey(),
        'bill_date' => '2026-12-01', 'status' => 'open', 'total_amount' => '0.00']);
    $bill->items()->create(['description' => 'Synthetic expense', 'quantity' => 1, 'unit_price' => '28.75', 'account_id' => $expense->id]);
    Account::where('team_id', $this->postingTeam->id)->where('account_number', 2000)->sole()->update(['is_active' => false]);

    expect(fn () => app(BillPostingService::class)->post($bill))->toThrow(DomainException::class, 'An active accounts payable control account (2000) is required.')
        ->and($bill->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

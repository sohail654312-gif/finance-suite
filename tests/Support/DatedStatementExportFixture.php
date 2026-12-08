<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\ConsolidationGroup;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalService;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;

final class DatedStatementExportFixture
{
    public readonly User $owner;

    public readonly Team $team;

    public readonly ConsolidationGroup $group;

    public readonly Invoice $invoice;

    public readonly Invoice $unpostedInvoice;

    public readonly JournalEntry $rejected;

    public function __construct(User $owner)
    {
        $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $this->team->forceFill(['accounting_setup_completed_at' => now(), 'accounting_setup' => ['currency' => 'USD']])->save();
        $this->owner = $owner->fresh();
        Auth::login($this->owner);
        app(TenantProvisioningService::class)->provisionChartOfAccounts($this->team);
        $usd = Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US dollar', 'symbol' => '$']);
        $usd->update(['is_default' => true]);
        Account::query()->where('team_id', $this->team->getKey())->update(['currency_id' => $usd->getKey()]);

        $this->journal('2026-11-29', '200.07', 1000, 3000, 'financing')->post();

        $customer = Customer::factory()->create(['team_id' => $this->team->getKey()]);
        $invoice = fn (string $number, string $date, string $amount): Invoice => Invoice::factory()->create([
            'team_id' => $this->team->getKey(), 'customer_id' => $customer->getKey(), 'invoice_number' => $number,
            'invoice_date' => $date, 'due_date' => '2026-12-20', 'total_amount' => $amount, 'payment_status' => 'pending',
        ]);
        $this->invoice = $invoice('STATEMENT-SYNTHETIC-001', '2026-11-30', '123.49');
        $futureInvoice = $invoice('STATEMENT-SYNTHETIC-002', '2026-12-02', '47.18');
        $this->unpostedInvoice = $invoice('STATEMENT-SYNTHETIC-003', '2026-12-01', '84.13');
        foreach ([$this->invoice, $futureInvoice] as $document) {
            app(InvoicePostingService::class)->post($document);
        }

        $vendor = Vendor::factory()->create(['team_id' => $this->team->getKey()]);
        $bill = Bill::factory()->create(['team_id' => $this->team->getKey(), 'vendor_id' => $vendor->getKey(),
            'bill_date' => '2026-11-30', 'due_date' => '2026-12-20', 'status' => 'open']);
        $bill->items()->create(['account_id' => $this->account(5100)->getKey(), 'description' => 'Synthetic operating expense',
            'unit_price' => '52.16', 'quantity' => 1]);
        app(BillPostingService::class)->post($bill->refresh());
        $payables = app(BillPaymentPostingService::class);
        $payables->post($payables->recordForReview($bill, [
            'payment_date' => '2026-12-01', 'amount' => '19.21', 'payment_method' => 'cash',
        ]));
        $receipts = app(PaymentPostingService::class);
        foreach ([[$this->invoice, '2026-11-30', '22.15'], [$this->invoice, '2026-12-01', '25.07'], [$futureInvoice, '2026-12-02', '11.09']] as [$source, $date, $amount]) {
            $receipts->post($this->receipt($source, $date, $amount));
        }
        $this->journal('2026-12-01', '91.11', 1100, 4000);

        setPermissionsTeamId($this->team->getKey());
        Role::findOrCreate('manager', 'web');
        $reviewer = User::factory()->create(['current_team_id' => $this->team->getKey()]);
        $this->team->users()->attach($reviewer, ['role' => 'accountant']);
        $reviewer->assignRole('manager');
        ApprovalRule::create(['team_id' => $this->team->getKey(), 'approvable_type' => 'JournalEntry',
            'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
        $this->rejected = $receipts->submitJournalForApproval($this->receipt($this->invoice, '2026-12-01', '61.33'));
        app(ApprovalService::class)->reject($this->rejected->approvalRequest()->sole()->steps()->sole(), $reviewer, 'Synthetic amount mismatch');

        $this->group = ConsolidationGroup::create(['name' => 'Synthetic dated statements', 'owner_team_id' => $this->team->getKey()]);
        $this->group->members()->attach($this->team);
    }

    public function account(int $number): Account
    {
        return Account::query()->where('team_id', $this->team->getKey())->where('account_number', $number)->sole();
    }

    private function receipt(Invoice $invoice, string $date, string $amount): Payment
    {
        return $invoice->payments()->create(['team_id' => $this->team->getKey(), 'payment_date' => $date, 'payment_amount' => $amount]);
    }

    private function journal(string $date, string $amount, int $debit, int $credit, ?string $activity = null): JournalEntry
    {
        $entry = JournalEntry::factory()->create(['team_id' => $this->team->getKey(), 'user_id' => $this->owner->getKey(),
            'entry_date' => $date, 'entry_type' => 'general', 'cash_flow_activity' => $activity]);
        $entry->lines()->createMany([
            ['account_id' => $this->account($debit)->getKey(), 'debit_amount' => $amount, 'credit_amount' => '0.00'],
            ['account_id' => $this->account($credit)->getKey(), 'debit_amount' => '0.00', 'credit_amount' => $amount],
        ]);

        return $entry;
    }
}

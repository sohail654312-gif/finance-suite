<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Team;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Notification::fake();
    $this->nativePostingOwner = User::factory()->create();
    $this->nativePostingTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->nativePostingOwner);
    $this->actingAs($this->nativePostingOwner->fresh());
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->nativePostingTeam);
    setPermissionsTeamId($this->nativePostingTeam->getKey());
    Role::findOrCreate('manager', 'web');
    $this->nativePostingChecker = User::factory()->create(['current_team_id' => $this->nativePostingTeam->getKey()]);
    $this->nativePostingTeam->users()->attach($this->nativePostingChecker, ['role' => 'accountant']);
    $this->nativePostingChecker->assignRole('manager');
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->nativePostingTeam);
});

function nativeApprovalPostingSource(string $kind, Team $team): Invoice|JournalEntry
{
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => $kind,
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    if ($kind === 'Invoice') {
        return Invoice::factory()->create(['team_id' => $team->getKey(), 'total_amount' => '100.01']);
    }
    $source = JournalEntry::factory()->create(['team_id' => $team->getKey(), 'user_id' => $team->user_id]);
    $debit = Account::where('team_id', $team->getKey())->where('account_number', 1100)->sole();
    $credit = Account::where('team_id', $team->getKey())->where('account_number', 4000)->sole();
    $source->lines()->create(['account_id' => $debit->getKey(), 'debit_amount' => '100.01', 'credit_amount' => '0.00']);
    $source->lines()->create(['account_id' => $credit->getKey(), 'credit_amount' => '100.01', 'debit_amount' => '0.00']);

    return $source;
}

it('rejects posting before independent approval despite forged flags', function (string $kind, bool $forged): void {
    $source = nativeApprovalPostingSource($kind, $this->nativePostingTeam);
    $source->submitForApproval();
    if ($forged) {
        $source->forceFill(['approval_status' => 'approved', 'approved_by' => $this->nativePostingChecker->getKey(), 'approved_at' => now()])->save();
    }
    expect(fn () => $source instanceof Invoice ? app(InvoicePostingService::class)->post($source) : $source->post())
        ->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::where('is_posted', true)->count())->toBe(0)
        ->and(Account::where('team_id', $this->nativePostingTeam->getKey())->where('balance', '!=', 0)->count())->toBe(0);
})->with([['Invoice', false], ['Invoice', true], ['JournalEntry', false], ['JournalEntry', true]]);

it('submits from the real table action and posts after an independent decision', function (string $kind): void {
    $source = nativeApprovalPostingSource($kind, $this->nativePostingTeam);
    $page = $kind === 'Invoice' ? ListInvoices::class : ListJournalEntries::class;
    Livewire::test($page)->callTableAction('submitForApproval', $source)->assertHasNoActionErrors();
    $request = $source->approvalRequest()->firstOrFail();
    expect($request->status)->toBe('pending')->and($request->approved_amount)->toBe('100.01');
    app(ApprovalService::class)->approve($request->steps()->firstOrFail(), $this->nativePostingChecker);
    Livewire::test($page)->callTableAction($kind === 'Invoice' ? 'postToLedger' : 'post', $source)->assertHasNoActionErrors();
    expect(JournalEntry::where('is_posted', true)->count())->toBe(1)
        ->and(Account::where('team_id', $this->nativePostingTeam->getKey())->where('account_number', 1100)->sole()->balance)->toBe('100.01')
        ->and(Account::where('team_id', $this->nativePostingTeam->getKey())->where('account_number', 4000)->sole()->balance)->toBe('100.01');
})->with(['Invoice', 'JournalEntry']);

it('does not reuse approval after a persisted amount or journal line changes', function (string $kind): void {
    $source = nativeApprovalPostingSource($kind, $this->nativePostingTeam);
    $source->submitForApproval();
    app(ApprovalService::class)->approve($source->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->nativePostingChecker);
    if ($source instanceof Invoice) {
        DB::table('invoices')->where('id', $source->getKey())->update(['total_amount' => '100.02']);
    } else {
        $source->lines()->where('debit_amount', '>', 0)->update(['debit_amount' => '100.02']);
        $source->lines()->where('credit_amount', '>', 0)->update(['credit_amount' => '100.02']);
    }
    expect(fn () => $source instanceof Invoice ? app(InvoicePostingService::class)->post($source) : $source->post())
        ->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::where('is_posted', true)->count())->toBe(0)
        ->and(Account::where('team_id', $this->nativePostingTeam->getKey())->where('balance', '!=', 0)->count())->toBe(0);
})->with(['Invoice', 'JournalEntry']);

it('does not bypass a separate generic journal policy for an automatically generated invoice journal', function (): void {
    $invoice = nativeApprovalPostingSource('Invoice', $this->nativePostingTeam);
    $invoice->submitForApproval();
    app(ApprovalService::class)->approve($invoice->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->nativePostingChecker);
    ApprovalRule::create(['team_id' => $this->nativePostingTeam->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    expect(fn () => app(InvoicePostingService::class)->post($invoice))->toThrow(ApprovalDeniedException::class);
    expect($invoice->fresh()->journal_entry_id)->toBeNull()->and(JournalEntry::count())->toBe(0);

    Livewire::test(ListInvoices::class)->callTableAction('submitGeneratedJournal', $invoice)->assertHasNoActionErrors();
    $draft = JournalEntry::query()->sole();
    expect($draft->generated_source)->toBe('Invoice:'.$invoice->getKey())
        ->and($draft->is_posted)->toBeFalse()->and($invoice->fresh()->journal_entry_id)->toBeNull();
    $request = $draft->approvalRequest()->firstOrFail();
    expect($request->approved_amount)->toBe('100.01');
    $this->nativePostingOwner->assignRole('manager');
    expect(fn () => app(ApprovalService::class)->approve($request->steps()->firstOrFail(), $this->nativePostingOwner->fresh()))
        ->toThrow(ApprovalDeniedException::class);
    expect(fn () => $draft->post())->toThrow(DomainException::class);
    expect(fn () => $draft->deleteQuietly())->toThrow(DomainException::class);
    $this->actingAs($this->nativePostingChecker);
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $request->steps()->firstOrFail())->assertHasNoActionErrors();
    $this->actingAs($this->nativePostingOwner->fresh());
    Livewire::test(ListInvoices::class)->callTableAction('postToLedger', $invoice)->assertHasNoActionErrors();
    expect($invoice->fresh()->journal_entry_id)->toBe($draft->getKey())->and($draft->fresh()->is_posted)->toBeTrue();
    expect(app(InvoicePostingService::class)->post($invoice)->getKey())->toBe($draft->getKey());
});

it('rebuilds a changed receipt and requires fresh independent journal approval', function (): void {
    $invoice = Invoice::factory()->create(['team_id' => $this->nativePostingTeam->getKey(), 'total_amount' => '100.01']);
    $payment = Payment::create(['team_id' => $this->nativePostingTeam->getKey(), 'invoice_id' => $invoice->getKey(),
        'payment_date' => '2026-06-02', 'payment_amount' => '50.01']);
    app(InvoicePostingService::class)->post($invoice);
    ApprovalRule::create(['team_id' => $this->nativePostingTeam->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $service = app(PaymentPostingService::class);
    $first = $service->submitJournalForApproval($payment);
    expect($service->submitJournalForApproval($payment)->getKey())->toBe($first->getKey());
    $decision = $first->approvalRequest()->firstOrFail()->steps()->firstOrFail();
    app(ApprovalService::class)->approve($decision, $this->nativePostingChecker);
    $payment->update(['payment_amount' => '50.02']);

    expect(fn () => $service->post($payment))->toThrow(ApprovalDeniedException::class);
    expect($first->fresh()->is_posted)->toBeFalse()->and($payment->fresh()->journal_entry_id)->toBeNull();
    $second = $service->submitJournalForApproval($payment);
    expect($second->getKey())->not->toBe($first->getKey());
    app(ApprovalService::class)->approve($second->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->nativePostingChecker);
    expect($service->post($payment)->getKey())->toBe($second->getKey())
        ->and($first->fresh()->is_posted)->toBeFalse()
        ->and(Account::where('team_id', $this->nativePostingTeam->getKey())->where('account_number', 1000)->sole()->balance)->toBe('50.02');
});

it('preserves the originally recorded header and provenance of a synthetic generated journal under ordinary edit attempts', function (string $field, string $replacement, string $message): void {
    $invoice = Invoice::factory()->create(['team_id' => $this->nativePostingTeam->getKey(), 'total_amount' => '100.01']);
    ApprovalRule::create(['team_id' => $this->nativePostingTeam->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $draft = app(InvoicePostingService::class)->submitJournalForApproval($invoice);
    $before = $draft->fresh()->getRawOriginal();
    $draft->setAttribute($field, $replacement);

    expect(fn () => $draft->save())->toThrow(DomainException::class, $message)
        ->and($draft->fresh()->getRawOriginal())->toBe($before)
        ->and($invoice->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(0);
})->with([
    ['memo', 'Ordinary revised draft description', 'generated journal header is immutable'],
    ['generated_fingerprint', 'accidental-local-placeholder', 'journal provenance is immutable'],
]);

it('requires a new generated review to be submitted from its source, not an earlier journal draft', function (): void {
    $invoice = Invoice::factory()->create(['team_id' => $this->nativePostingTeam->getKey(), 'total_amount' => '100.01']);
    ApprovalRule::create(['team_id' => $this->nativePostingTeam->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $service = app(InvoicePostingService::class);
    $previous = $service->submitJournalForApproval($invoice);
    $invoice->update(['total_amount' => '105.02']);
    $new = $service->submitJournalForApproval($invoice);
    $before = $previous->approvalRequest()->sole()->getRawOriginal();

    expect($previous->getKey())->not->toBe($new->getKey())
        ->and(fn () => $previous->submitForApproval())->toThrow(ApprovalDeniedException::class, 'Submit a new review from the source document')
        ->and($previous->approvalRequest()->sole()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(0);
});

it('shows verified synthetic EUR currency after an independently reviewed source journal posts', function (): void {
    Http::preventStrayRequests();
    $team = $this->nativePostingTeam;
    $eur = Currency::firstOrCreate(['code' => 'EUR'], ['name' => 'Euro synthetic verification', 'symbol' => 'EUR']);
    Account::where('team_id', $team->getKey())->whereIn('account_number', [1100, 4000])->update(['currency_id' => $eur->getKey()]);
    $invoice = nativeApprovalPostingSource('Invoice', $team);
    $invoice->submitForApproval();
    app(ApprovalService::class)->approve($invoice->approvalRequest()->sole()->steps()->sole(), $this->nativePostingChecker);
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $service = app(InvoicePostingService::class);
    $draft = $service->submitJournalForApproval($invoice);
    app(ApprovalService::class)->approve($draft->approvalRequest()->sole()->steps()->sole(), $this->nativePostingChecker);
    $posted = $service->post($invoice);
    $team->forceFill(['accounting_setup' => ['currency' => 'USD']])->save();
    $before = [$invoice->fresh()->getRawOriginal(), $posted->fresh()->getRawOriginal()];

    Livewire::test(ListInvoices::class)->assertCanSeeTableRecords([$invoice])
        ->assertSee('EUR 100.01')->assertDontSee('USD 100.01');
    expect($posted->getKey())->toBe($draft->getKey())
        ->and([$invoice->fresh()->getRawOriginal(), $posted->fresh()->getRawOriginal()])->toBe($before)
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(1);
    Http::assertNothingSent();
});

it('rolls back a prepared journal if the accounting review policy is no longer available at submission', function (): void {
    Http::preventStrayRequests();
    $team = $this->nativePostingTeam;
    $invoice = nativeApprovalPostingSource('Invoice', $team);
    $invoice->submitForApproval();
    app(ApprovalService::class)->approve($invoice->approvalRequest()->sole()->steps()->sole(), $this->nativePostingChecker);
    $policy = ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $before = $invoice->fresh()->getRawOriginal();
    $events = JournalEntry::getEventDispatcher();
    JournalEntry::setEventDispatcher(clone $events);
    try {
        JournalEntry::created(static function (JournalEntry $entry) use ($policy): void {
            if ($entry->generated_source !== null) {
                // Simulate a policy update between draft preparation and its
                // second policy read. Both remain inside this transaction.
                ApprovalRule::whereKey($policy->getKey())->update(['is_active' => false]);
            }
        });
        expect(fn () => app(InvoicePostingService::class)->submitJournalForApproval($invoice))
            ->toThrow(ApprovalDeniedException::class, 'The journal policy changed while submitting this draft.');
    } finally {
        JournalEntry::setEventDispatcher($events);
    }

    expect($invoice->fresh()->getRawOriginal())->toBe($before)
        ->and($policy->fresh()->is_active)->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('declines a recovered review record when its attached document does not support the approval contract', function (): void {
    Http::preventStrayRequests();
    $team = $this->nativePostingTeam;
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $policy = ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'Invoice',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $request = ApprovalRequest::create([
        'team_id' => $team->getKey(), 'approvable_type' => $customer->getMorphClass(), 'approvable_id' => $customer->getKey(),
        'rule_id' => $policy->getKey(), 'status' => 'pending', 'current_step' => 1,
    ]);
    $step = $request->steps()->create(['position' => 1, 'role' => 'manager', 'status' => 'pending'])->refresh();
    $before = [$customer->fresh()->getRawOriginal(), $step->getRawOriginal(), $request->fresh()->getRawOriginal()];

    expect(fn () => app(ApprovalService::class)->approve($step, $this->nativePostingChecker))
        ->toThrow(ApprovalDeniedException::class, 'This document does not support approval.')
        ->and([$customer->fresh()->getRawOriginal(), $step->fresh()->getRawOriginal(), $request->fresh()->getRawOriginal()])->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows a neutral pending-review document label if the original request becomes unavailable in the table projection', function (): void {
    $step = new ApprovalStep(['position' => 1, 'role' => 'manager', 'status' => 'pending']);
    $step->setRelation('request', null);
    $page = Livewire::test(PendingApprovals::class)->assertSuccessful();

    $label = $page->instance()->getTable()->getColumn('document')->record($step)->getState();

    expect($label)->toBe('—')->and(ApprovalRequest::query()->count())->toBe(0);
});

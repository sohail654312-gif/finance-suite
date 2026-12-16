<?php

declare(strict_types=1);

use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\RelationManagers\PaymentsRelationManager;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\SupplierPaymentCorrectionPreview;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->previewTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->previewTeam);
    $vendor = Vendor::factory()->create(['team_id' => $this->previewTeam->getKey()]);
    $expense = Account::where('team_id', $this->previewTeam->getKey())->where('account_number', 5100)->sole();
    $this->previewBill = Bill::factory()->create(['team_id' => $this->previewTeam->getKey(), 'vendor_id' => $vendor->getKey(),
        'bill_date' => '2026-06-01', 'due_date' => '2026-07-01', 'total_amount' => '0.00', 'status' => 'open']);
    $this->previewBill->items()->create([
        'account_id' => $expense->getKey(), 'description' => 'Synthetic supplier service', 'quantity' => 1, 'unit_price' => '60.02',
    ]);
    app(BillPostingService::class)->post($this->previewBill->refresh());
    $this->previewTeam->forceFill(['books_locked_before' => '2026-06-01'])->save();
});

function correctionPreviewPayment(Bill $bill, string $amount, bool $post = true): BillPayment
{
    $payment = $bill->recordPayment(['payment_date' => '2026-06-02', 'amount' => $amount]);
    if ($post) {
        app(BillPaymentPostingService::class)->post($payment);
    }

    return $payment;
}

function correctionPreviewState(): array
{
    return collect([
        'bill_payments', 'bills', 'vendor_credit_applications', 'journal_entries', 'journal_entry_lines',
        'accounts', 'audit_logs', 'approval_requests', 'approval_steps',
    ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderByRaw('1')->get()->toJson()])->all();
}

it('returns deterministic tenant-scoped payment and allocation evidence without writes', function (string $amount, string $status, string $due): void {
    $payment = correctionPreviewPayment($this->previewBill, $amount);
    $before = correctionPreviewState();
    $service = app(SupplierPaymentCorrectionPreview::class);
    $first = $service->inspect($payment->getKey(), '2026-06-03');
    expect($first)->toMatchArray([
        'kind' => 'preview', 'effective_date' => '2026-06-03', 'period_status' => 'within_native_cutoff',
        'amount' => $amount, 'currency' => null, 'recorder_evidence_present' => true,
        'payment_journal' => 'verified', 'bill_journal' => 'verified',
        'bill' => ['status' => $this->previewBill->fresh()->status, 'payment_status' => $status, 'cash_payments' => 1, 'credit_applications' => 0,
            'cash_allocated' => $amount, 'outstanding' => $due],
        'reason_codes' => ['transaction_currency_unrecorded', 'open_period_unverified'],
    ])->and($service->inspect($payment->getKey(), '2026-06-03'))->toBe($first)
        ->and(correctionPreviewState())->toBe($before);
})->with([['60.02', 'paid', '0.00'], ['30.01', 'partial', '30.01']]);

it('reports several cash payments on one bill and identifies an unposted allocation', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '20.01');
    correctionPreviewPayment($this->previewBill, '10.00', post: false);

    $preview = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-03');
    expect($preview['amount'])->toBe('20.01')
        ->and($preview['bill'])->toMatchArray(['cash_payments' => 2, 'cash_allocated' => '30.01', 'outstanding' => '30.01'])
        ->and($preview['reason_codes'])->toContain('multiple_cash_payments_require_review', 'unposted_cash_allocations');
});

it('reports credit allocations and an inconsistent persisted cash summary', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '20.02');
    $credit = VendorCredit::create(['vendor_id' => $this->previewBill->vendor_id, 'credit_date' => '2026-06-02', 'total_amount' => '10.00']);
    $credit->applyToBill($this->previewBill->getKey(), '10.00');
    $service = app(SupplierPaymentCorrectionPreview::class);
    $preview = $service->inspect($payment->getKey(), '2026-06-03');
    expect($preview['bill'])->toMatchArray(['credit_applications' => 1, 'cash_allocated' => '20.02', 'outstanding' => '30.00'])
        ->and($preview['reason_codes'])->toContain('credit_allocations_require_review');

    DB::table('bills')->where('bill_id', $this->previewBill->getKey())->update(['amount_paid' => '20.03']);
    $preview = $service->inspect($payment->getKey(), '2026-06-03');
    expect($preview['bill'])->toMatchArray(['cash_allocated' => null, 'outstanding' => null])
        ->and($preview['reason_codes'])->toContain('settlement_totals_inconsistent');
});

it('reports missing recorder evidence and a missing or inconsistent payment journal', function (string $link): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01', post: false);
    $foreignJournal = null;
    if ($link === 'foreign') {
        $foreignTeam = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
        $foreignJournal = JournalEntry::factory()->create(['team_id' => $foreignTeam->getKey()]);
    }
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update([
        'requested_by' => null,
        'journal_entry_id' => match ($link) {
            'bill' => $this->previewBill->journal_entry_id,
            'foreign' => $foreignJournal->getKey(),
            default => null,
        },
    ]);

    $result = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-03');
    $status = $link === 'missing' ? 'missing' : 'inconsistent';
    expect($result['recorder_evidence_present'])->toBeFalse()
        ->and($result['payment_journal'])->toBe($status)
        ->and($result['reason_codes'])->toContain('recorder_evidence_missing', 'payment_journal_'.$status);
})->with(['missing', 'bill', 'foreign']);

it('reports a prior posted reversal in imported supplier payment history without changing any record', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01', post: false);
    $accounts = Account::where('team_id', $this->previewTeam->getKey())->whereIn('account_number', [1000, 2000])->get()->keyBy('account_number');
    $journal = JournalEntry::factory()->create(['team_id' => $this->previewTeam->getKey(), 'entry_date' => '2026-06-02',
        'entry_type' => 'general', 'reference_number' => 'bill-payment:'.$payment->getKey()]);
    $journal->lines()->createMany([
        ['account_id' => $accounts[2000]->getKey(), 'debit_amount' => '30.01', 'credit_amount' => '0.00'],
        ['account_id' => $accounts[1000]->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '30.01'],
    ]);
    $journal->post();
    $journal->reverse('2026-06-03');
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update(['journal_entry_id' => $journal->getKey()]);
    $before = correctionPreviewState();

    $preview = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-04');
    expect($journal->reversal()->sole()->is_posted)->toBeTrue()
        ->and($preview['payment_journal'])->toBe('reversal_link_present')
        ->and($preview['reason_codes'])->toContain('payment_journal_reversal_link_present')
        ->and(correctionPreviewState())->toBe($before);
});

it('withholds amounts derived from a malformed legacy payment without changing its posted history', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update(['amount' => '-30.01']);
    $before = correctionPreviewState();

    $preview = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-03');
    expect($preview['amount'])->toBeNull()
        ->and($preview['payment_journal'])->toBe('inconsistent')
        ->and($preview['bill'])->toMatchArray(['cash_allocated' => null, 'outstanding' => null])
        ->and($preview['reason_codes'])->toContain('payment_amount_unverified', 'payment_journal_inconsistent', 'settlement_amounts_unverified')
        ->and(correctionPreviewState())->toBe($before);
});

it('requires an explicit date and reports the current native close cutoff', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    $service = app(SupplierPaymentCorrectionPreview::class);
    expect(fn () => $service->inspect($payment->getKey(), '2026-02-30'))->toThrow(ValidationException::class);
    $this->previewTeam->forceFill(['books_locked_before' => null])->save();
    expect($service->inspect($payment->getKey(), '2026-06-03')['reason_codes'])->toContain('period_cutoff_unconfigured');

    $this->previewTeam->forceFill(['books_locked_before' => '2026-06-04'])->save();
    $preview = $service->inspect($payment->getKey(), '2026-06-01');
    expect($preview['period_status'])->toBe('closed_by_native_cutoff')
        ->and($preview['reason_codes'])->toContain('period_closed_by_native_cutoff', 'payment_or_effective_date_inconsistent');
});

it('uses persisted accounting membership and hides foreign payment existence', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    $service = app(SupplierPaymentCorrectionPreview::class);
    $accountant = User::factory()->create(['current_team_id' => $this->previewTeam->getKey()]);
    $this->previewTeam->users()->attach($accountant, ['role' => 'accountant']);
    $this->actingAs($accountant);
    expect($service->inspect($payment->getKey(), '2026-06-03')['amount'])->toBe('30.01');

    $this->previewTeam->users()->updateExistingPivot($accountant, ['role' => 'viewer']);
    expect(fn () => $service->inspect($payment->getKey(), '2026-06-03'))->toThrow(HttpException::class);
    $this->previewTeam->users()->detach($accountant);
    expect(fn () => $service->inspect($payment->getKey(), '2026-06-03'))->toThrow(HttpException::class);

    $outsider = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($outsider);
    $this->actingAs($outsider->fresh());
    expect(fn () => $service->inspect($payment->getKey(), '2026-06-03'))->toThrow(ModelNotFoundException::class);
});

it('shows a date-specific read-only preview through the native bill payment history', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    $draft = correctionPreviewPayment($this->previewBill, '1.01', post: false);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
    $record = $this->previewBill->fresh();
    $before = correctionPreviewState();
    $action = TestAction::make('previewCorrection')->table($payment);

    $page = Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $record, 'pageClass' => EditBill::class])
        ->assertActionHidden(TestAction::make('previewCorrection')->table($draft))
        ->assertActionVisible($action)
        ->mountAction($action)
        ->assertActionMounted($action)
        ->assertMountedActionModalSee('Preview only — not posted or approved.')
        ->assertMountedActionModalSee('Choose a proposed date to inspect the existing payment.');

    $page->fillForm(['effective_date' => '2026-06-03'])
        ->assertMountedActionModalSee('Current bill outstanding')
        ->assertMountedActionModalSee('29.00')
        ->assertMountedActionModalSee('Not recorded')
        ->assertMountedActionModalSee('Open period unverified')
        ->assertMountedActionModalSee('Unposted cash allocations');
    $page->fillForm(['effective_date' => '2026-05-31'])
        ->assertMountedActionModalSee('Period closed by native cutoff')
        ->assertMountedActionModalDontSee('Open period unverified');

    expect(correctionPreviewState())->toBe($before);
});

it('shows the unmodified outstanding of a single posted partial payment without inventing currency', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
    $record = $this->previewBill->fresh();
    $action = TestAction::make('previewCorrection')->table($payment);
    $before = correctionPreviewState();

    $page = Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $record, 'pageClass' => EditBill::class])
        ->mountAction($action)->fillForm(['effective_date' => '2026-06-03']);
    $page->assertMountedActionModalSee('30.01')
        ->assertMountedActionModalSee('Transaction currency unrecorded')
        ->assertMountedActionModalSee('No proposed posting or new balance is calculated here');
    $page->fillForm(['effective_date' => null])->assertMountedActionModalSee('This date is not saved.');
    expect(correctionPreviewState())->toBe($before);
});

it('flags incomplete source-bill evidence in an imported supplier payment preview without modifying the source', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    $another = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $differentVendor = Vendor::factory()->create(['team_id' => $another->id]);
    // Disposable legacy fixture only: the original supplier cannot be verified.
    DB::table('bills')->where('bill_id', $this->previewBill->getKey())->update([
        'vendor_id' => $differentVendor->getKey(), 'journal_entry_id' => null, 'status' => 'draft',
    ]);
    $before = correctionPreviewState();

    $preview = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-03');
    expect($preview['kind'])->toBe('preview')->and($preview['bill_journal'])->toBe('missing')
        ->and($preview['reason_codes'])->toContain('bill_journal_missing', 'bill_vendor_link_unverified', 'bill_status_unsupported')
        ->and(correctionPreviewState())->toBe($before);
    Http::assertNothingSent();
});

it('does not verify a balanced supplier payment journal if its posting lines do not support the native payment', function (bool $split): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01', post: false);
    $accounts = Account::where('team_id', $this->previewTeam->id)->whereIn('account_number', [1000, 2000, 5100])
        ->get()->keyBy('account_number');
    $journal = JournalEntry::factory()->create(['team_id' => $this->previewTeam->id, 'entry_date' => '2026-06-02',
        'entry_type' => 'general', 'reference_number' => 'bill-payment:'.$payment->getKey()]);
    if ($split) {
        $journal->lines()->createMany([
            ['account_id' => $accounts[2000]->id, 'debit_amount' => '15.00', 'credit_amount' => '0.00'],
            ['account_id' => $accounts[5100]->id, 'debit_amount' => '15.01', 'credit_amount' => '0.00'],
            ['account_id' => $accounts[1000]->id, 'debit_amount' => '0.00', 'credit_amount' => '30.01'],
        ]);
    } else {
        $journal->lines()->createMany([
            ['account_id' => $accounts[5100]->id, 'debit_amount' => '30.01', 'credit_amount' => '0.00'],
            ['account_id' => $accounts[1000]->id, 'debit_amount' => '0.00', 'credit_amount' => '30.01'],
        ]);
    }
    // Simulate an already imported posting in the isolated accounting fixture.
    $journal->post();
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update(['journal_entry_id' => $journal->getKey()]);
    $before = correctionPreviewState();

    $preview = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-03');
    expect($journal->fresh()->isBalanced())->toBeTrue()
        ->and($preview['payment_journal'])->toBe('inconsistent')
        ->and($preview['reason_codes'])->toContain('payment_journal_inconsistent')
        ->and(correctionPreviewState())->toBe($before);
    Http::assertNothingSent();
})->with(['split posting' => true, 'wrong account' => false]);

it('shows the date warning rather than calculations when the read-only correction service declines the selected date', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    $record = $this->previewBill->fresh();
    $before = correctionPreviewState();

    $this->app->instance(SupplierPaymentCorrectionPreview::class, new class()
    {
        public function inspect(int $id, string $date): never
        {
            throw ValidationException::withMessages(['effective_date' => 'Synthetic date validation refusal.']);
        }
    });

    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $record, 'pageClass' => EditBill::class])
        ->mountAction(TestAction::make('previewCorrection')->table($payment))
        ->fillForm(['effective_date' => '2026-06-03'])
        ->assertMountedActionModalSee('Enter a valid proposed effective date.')
        ->assertMountedActionModalDontSee('Current bill outstanding');

    expect(correctionPreviewState())->toBe($before);
    Http::assertNothingSent();
});

it('marks a payment journal unverified when a cash account is unavailable from the review projection', function (): void {
    $payment = correctionPreviewPayment($this->previewBill, '30.01');
    $cash = Account::query()->where('team_id', $this->previewTeam->getKey())->where('account_number', 1000)->sole();
    $before = correctionPreviewState();
    $scopes = (new Account())->getAllGlobalScopes();
    try {
        Account::addGlobalScope('temporary-synthetic-projection', static fn ($query) => $query->whereKeyNot($cash->getKey()));
        $result = app(SupplierPaymentCorrectionPreview::class)->inspect($payment->getKey(), '2026-06-03');
    } finally {
        Account::setAllGlobalScopes($scopes);
    }

    expect($result['payment_journal'])->toBe('inconsistent')
        ->and(correctionPreviewState())->toBe($before);
    Http::assertNothingSent();
});

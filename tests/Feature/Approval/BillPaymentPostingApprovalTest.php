<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\ApprovalRules\Pages\EditApprovalRule;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Filament\App\Resources\Bills\RelationManagers\PaymentsRelationManager;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\BankConnection;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalService;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\GeneralLedgerService;
use App\Services\NativeControlReconciliationService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Notification::fake();
    Http::fake();
    $owner = User::factory()->create();
    $this->paymentReviewTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->paymentReviewMaker = $owner->fresh();
    $this->actingAs($this->paymentReviewMaker);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($this->paymentReviewTeam);
    setPermissionsTeamId($this->paymentReviewTeam->getKey());
    Role::findOrCreate('manager', 'web');
    $this->paymentReviewChecker = User::factory()->create(['current_team_id' => $this->paymentReviewTeam->getKey()]);
    $this->paymentReviewTeam->users()->attach($this->paymentReviewChecker, ['role' => 'accountant']);
    $this->paymentReviewChecker->assignRole('manager');
    $vendor = Vendor::factory()->create(['team_id' => $this->paymentReviewTeam->getKey()]);
    $expense = Account::where('team_id', $this->paymentReviewTeam->getKey())->where('account_number', 5100)->sole();
    $this->paymentReviewBill = Bill::factory()->create(['team_id' => $this->paymentReviewTeam->getKey(), 'vendor_id' => $vendor->getKey(),
        'status' => 'open', 'bill_date' => '2026-06-01', 'due_date' => '2027-01-01', 'total_amount' => '0.00']);
    $this->paymentReviewBill->items()->create(['account_id' => $expense->getKey(), 'description' => 'Supplier service', 'quantity' => 1, 'unit_price' => '60.02']);
    app(BillPostingService::class)->post($this->paymentReviewBill->refresh());
    $this->paymentReviewRule = ApprovalRule::create(['team_id' => $this->paymentReviewTeam->getKey(), 'approvable_type' => 'BillPayment',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $this->paymentReviewData = ['payment_date' => '2026-06-02', 'amount' => '30.01', 'payment_method' => 'bank_transfer', 'reference_number' => 'ALREADY-PAID'];
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
});

function reviewedSupplierPayment(object $test): BillPayment
{
    return app(BillPaymentPostingService::class)->recordForReview($test->paymentReviewBill, $test->paymentReviewData);
}

it('binds a pending payment review to exact source details and blocks posting before approval', function (): void {
    $payment = reviewedSupplierPayment($this);
    $request = $payment->approvalRequest()->firstOrFail();
    expect($payment->requested_by)->toBe($this->paymentReviewMaker->getKey())->and($payment->team_id)->toBe($this->paymentReviewTeam->getKey())
        ->and($request->requested_by)->toBe($this->paymentReviewMaker->getKey())->and($request->approved_amount)->toBe('30.01')
        ->and($request->candidate_snapshot['fields']['reference_number'])->toBe('ALREADY-PAID')
        ->and($request->candidate_snapshot['bill_source']['journal_entry_id'])->toBe((string) $this->paymentReviewBill->journal_entry_id);
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1)->and($payment->fresh()->journal_entry_id)->toBeNull();
});

it('posts approved supplier cash once with exact ledger and settlement balances', function (): void {
    $payment = reviewedSupplierPayment($this);
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    $entry = app(BillPaymentPostingService::class)->post($payment);
    expect($entry->is_posted)->toBeTrue()->and($entry->cash_flow_activity)->toBe('operating')
        ->and($entry->lines()->where('debit_amount', '>', 0)->sole()->debit_amount)->toBe('30.01')
        ->and($payment->fresh()->approved_by)->toBe($this->paymentReviewChecker->getKey())
        ->and($this->paymentReviewBill->fresh()->amount_due)->toBe('30.01')
        ->and(Account::where('team_id', $this->paymentReviewTeam->getKey())->where('account_number', 2000)->sole()->balance)->toBe('30.01')
        ->and(Account::where('team_id', $this->paymentReviewTeam->getKey())->where('account_number', 1000)->sole()->balance)->toBe('-30.01');
    expect(app(BillPaymentPostingService::class)->post($payment)->getKey())->toBe($entry->getKey())->and(JournalEntry::count())->toBe(2);
    Http::assertNothingSent();
});

it('does not trust manually forged approval flags', function (): void {
    $payment = reviewedSupplierPayment($this);
    $payment->forceFill(['approval_status' => 'approved', 'approved_at' => now(), 'approved_by' => $this->paymentReviewChecker->getKey()])->saveQuietly();
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1)->and($payment->approvalRequest()->firstOrFail()->status)->toBe('pending');
});

it('blocks supplier cash when persisted approval evidence is incomplete or contradictory', function (string $change, string $message): void {
    $payment = reviewedSupplierPayment($this);
    $request = $payment->approvalRequest()->sole();
    $step = $request->steps()->sole();
    app(ApprovalService::class)->approve($step, $this->paymentReviewChecker);
    match ($change) {
        'missing step' => $request->steps()->delete(),
        'missing decision time' => $request->steps()->whereKey($step->getKey())->update(['decided_at' => null]),
        'rejected decision' => $request->steps()->whereKey($step->getKey())->update(['status' => 'rejected']),
        'original recorder as reviewer' => $request->steps()->whereKey($step->getKey())->update(['decided_by' => $payment->requested_by]),
    };

    $readState = fn (): array => [
        $payment->fresh()->getRawOriginal(), $this->paymentReviewBill->fresh()->getRawOriginal(),
        $request->fresh()->getRawOriginal(), $request->steps()->orderBy('id')->get()->map->getRawOriginal()->all(),
        JournalEntry::count(), Account::query()->orderBy('id')->pluck('balance', 'id')->all(),
    ];
    $before = $readState();
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class, $message);
    expect($payment->fresh()->journal_entry_id)->toBeNull()
        ->and($request->fresh()->status)->toBe('approved')
        ->and($this->paymentReviewBill->fresh()->amount_due)->toBe('30.01')
        ->and(JournalEntry::count())->toBe(1)
        ->and($readState())->toBe($before);
})->with([
    ['missing step', 'approval chain is incomplete'],
    ['missing decision time', 'requires independent authorized reviewers'],
    ['rejected decision', 'requires independent authorized reviewers'],
    ['original recorder as reviewer', 'requires independent authorized reviewers'],
]);

it('requires approval summary fields to agree with the independent review evidence', function (): void {
    $payment = reviewedSupplierPayment($this);
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    $payment->refresh()->forceFill(['approved_by' => $this->paymentReviewMaker->getKey()])->saveQuietly();
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class, 'summary differs');
    expect(JournalEntry::count())->toBe(1);
});

it('retains review history and freezes the approval metadata of posted payments', function (): void {
    $payment = reviewedSupplierPayment($this);
    expect(fn () => $payment->deleteQuietly())->toThrow(DomainException::class, 'review history');
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    app(BillPaymentPostingService::class)->post($payment);
    $payment->refresh()->forceFill(['approval_status' => 'draft']);
    expect(fn () => $payment->saveQuietly())->toThrow(DomainException::class, 'immutable');
    expect($payment->fresh()->approval_status)->toBe('approved')->and($payment->approvalRequest()->firstOrFail()->status)->toBe('approved');
});

it('does not let another submitter launder the recorder into an independent reviewer', function (): void {
    $this->paymentReviewMaker->assignRole('manager');
    $payment = $this->paymentReviewBill->recordPayment($this->paymentReviewData);
    $this->actingAs($this->paymentReviewChecker);
    $payment->submitForApproval();
    $step = $payment->approvalRequest()->firstOrFail()->steps()->firstOrFail();
    expect(app(ApprovalService::class)->canAct($step, $this->paymentReviewMaker))->toBeFalse()
        ->and(app(ApprovalService::class)->canAct($step, $this->paymentReviewChecker))->toBeFalse();
    expect(fn () => app(ApprovalService::class)->approve($step, $this->paymentReviewMaker))->toThrow(ApprovalDeniedException::class);
    expect($step->fresh()->status)->toBe('pending');
});

it('invalidates review when persisted payment or bill facts change', function (string $field): void {
    $payment = reviewedSupplierPayment($this);
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    if ($field === 'bill total') {
        DB::table('bills')->where('bill_id', $this->paymentReviewBill->getKey())->update(['total_amount' => '60.03']);
    } elseif ($field === 'policy') {
        $this->paymentReviewRule->update(['steps' => ['manager', 'manager']]);
    } else {
        $payment->{$field} = match ($field) {
            'amount' => '30.02', 'payment_date' => '2026-06-03', 'payment_method' => 'cash', 'reference_number' => 'CHANGED',
            'bank_account_id' => BankConnection::factory()->create(['team_id' => $this->paymentReviewTeam->getKey(), 'status' => 'active'])->getKey(),
        };
        $payment->save();
    }
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1)->and($payment->fresh()->journal_entry_id)->toBeNull();
})->with(['amount', 'payment_date', 'payment_method', 'reference_number', 'bank_account_id', 'bill total', 'policy']);

it('rechecks the reviewers accounting role and membership before posting approved cash', function (string $change): void {
    $payment = reviewedSupplierPayment($this);
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    if ($change === 'role') {
        $this->paymentReviewTeam->users()->updateExistingPivot($this->paymentReviewChecker, ['role' => 'viewer']);
    } else {
        $this->paymentReviewTeam->users()->detach($this->paymentReviewChecker);
    }
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1);
})->with(['role', 'membership']);

it('preserves the recorder and derived team through eventless model writes', function (string $operation, string $field): void {
    $payment = reviewedSupplierPayment($this);
    $payment->forceFill([$field => $this->paymentReviewChecker->getKey()]);
    expect(fn () => $payment->{$operation}())->toThrow(DomainException::class);
    expect($payment->fresh()->requested_by)->toBe($this->paymentReviewMaker->getKey());
})->with(['saveQuietly', 'saveOrIgnore'])->with(['requested_by', 'team_id']);

it('does not invent a recorder for historical payment records', function (): void {
    $payment = $this->paymentReviewBill->recordPayment($this->paymentReviewData);
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update(['requested_by' => null]);
    expect(fn () => $payment->fresh()->submitForApproval())->toThrow(ApprovalDeniedException::class, 'known recorder');
    expect($payment->fresh()->requested_by)->toBeNull()->and($payment->approvalRequest()->exists())->toBeFalse();
});

it('rolls back review creation when the payment predates the bill or exceeds the balance', function (string $change): void {
    $data = $this->paymentReviewData;
    $data[$change === 'date' ? 'payment_date' : 'amount'] = $change === 'date' ? '2026-05-31' : '60.03';
    expect(fn () => app(BillPaymentPostingService::class)->recordForReview($this->paymentReviewBill, $data))->toThrow(DomainException::class);
    expect(BillPayment::count())->toBe(0)->and($this->paymentReviewBill->fresh()->amount_paid)->toBe('0.00')->and(JournalEntry::count())->toBe(1);
})->with(['date', 'amount']);

it('retains separate journal approval instead of bypassing a generic journal policy', function (): void {
    $payment = reviewedSupplierPayment($this);
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    ApprovalRule::create(['team_id' => $this->paymentReviewTeam->getKey(), 'approvable_type' => 'JournalEntry', 'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1)->and($payment->fresh()->journal_entry_id)->toBeNull();
    $service = app(BillPaymentPostingService::class);
    $draft = $service->submitJournalForApproval($payment);
    expect($draft->is_posted)->toBeFalse()->and($payment->fresh()->journal_entry_id)->toBeNull();
    app(ApprovalService::class)->approve($draft->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    expect($service->post($payment)->getKey())->toBe($draft->getKey())
        ->and($payment->fresh()->journal_entry_id)->toBe($draft->getKey());
    Http::assertNothingSent();
});

it('prepares and posts a separate reviewed journal for an open bill', function (): void {
    $bill = Bill::factory()->create(['team_id' => $this->paymentReviewTeam->getKey(), 'vendor_id' => $this->paymentReviewBill->vendor_id,
        'status' => 'open', 'bill_date' => '2026-06-01', 'due_date' => '2027-01-01', 'total_amount' => '0.00']);
    $expense = Account::where('team_id', $this->paymentReviewTeam->getKey())->where('account_number', 5100)->sole();
    $bill->items()->create(['account_id' => $expense->getKey(), 'description' => 'Second service', 'quantity' => 1, 'unit_price' => '9.99']);
    ApprovalRule::create(['team_id' => $this->paymentReviewTeam->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    Livewire::test(ListBills::class)->callTableAction('submitGeneratedJournal', $bill)->assertHasNoActionErrors();
    $draft = JournalEntry::where('generated_source', 'Bill:'.$bill->getKey())->sole();
    expect($bill->fresh()->journal_entry_id)->toBeNull()->and($draft->is_posted)->toBeFalse();
    app(ApprovalService::class)->approve($draft->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    Livewire::test(ListBills::class)->callTableAction('postToLedger', $bill)->assertHasNoActionErrors();
    expect($bill->fresh()->journal_entry_id)->toBe($draft->getKey())
        ->and($expense->fresh()->balance)->toBe('70.01');
});

it('invalidates payment review after an authorized policy edit through the real screen', function (): void {
    $payment = reviewedSupplierPayment($this);
    app(ApprovalService::class)->approve($payment->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $this->paymentReviewChecker);
    Livewire::test(EditApprovalRule::class, ['record' => $this->paymentReviewRule->getRouteKey()])
        ->fillForm(['min_amount' => '0.01'])->call('save')->assertHasNoFormErrors();
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1);
});

it('allows a below threshold payment without inventing an independent review requirement', function (): void {
    $this->paymentReviewRule->update(['min_amount' => '40.00']);
    $payment = reviewedSupplierPayment($this);
    expect($payment->approval_status)->toBe('approved')->and($payment->approvalRequest()->exists())->toBeFalse();
    expect(app(BillPaymentPostingService::class)->post($payment)->is_posted)->toBeTrue();
});

it('requires a new submission after rejection and never posts a rejected request', function (): void {
    $payment = reviewedSupplierPayment($this);
    $service = app(ApprovalService::class);
    $step = $payment->approvalRequest()->firstOrFail()->steps()->firstOrFail();
    $service->reject($step, $this->paymentReviewChecker, 'Reference evidence requires correction.');
    expect($payment->fresh()->approval_status)->toBe('rejected');
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
    $payment->refresh()->submitForApproval();
    $current = $payment->approvalRequest()->firstOrFail();
    expect($current->steps()->firstOrFail()->getKey())->not->toBe($step->getKey());
    $service->approve($current->steps()->firstOrFail(), $this->paymentReviewChecker);
    expect(app(BillPaymentPostingService::class)->post($payment)->is_posted)->toBeTrue();
});

it('rechecks reviewer roles before a decision and rejects an unposted source bill', function (): void {
    $payment = reviewedSupplierPayment($this);
    $step = $payment->approvalRequest()->firstOrFail()->steps()->firstOrFail();
    $this->paymentReviewTeam->users()->updateExistingPivot($this->paymentReviewChecker, ['role' => 'viewer']);
    expect(app(ApprovalService::class)->canAct($step, $this->paymentReviewChecker))->toBeFalse();
    expect(fn () => app(ApprovalService::class)->approve($step, $this->paymentReviewChecker))->toThrow(ApprovalDeniedException::class);
    $unposted = Bill::factory()->create(['team_id' => $this->paymentReviewTeam->getKey()]);
    expect(fn () => app(BillPaymentPostingService::class)->recordForReview($unposted, $this->paymentReviewData))
        ->toThrow(DomainException::class, 'Post the source bill');
    expect(BillPayment::count())->toBe(1);
});

it('executes record review decision and post through the real bill and approval screens', function (): void {
    Livewire::test(ListBills::class)->callTableAction('recordPaymentForReview', $this->paymentReviewBill, data: $this->paymentReviewData)->assertHasNoActionErrors();
    $payment = BillPayment::sole();
    $this->actingAs($this->paymentReviewChecker);
    $step = $payment->approvalRequest()->firstOrFail()->steps()->firstOrFail();
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $step)->assertHasNoActionErrors();
    expect($payment->fresh()->approval_status)->toBe('approved');
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $this->paymentReviewBill->fresh(), 'pageClass' => EditBill::class])
        ->assertCanSeeTableRecords([$payment])->callTableAction('postToLedger', $payment)->assertHasNoActionErrors();
    expect($payment->fresh()->journalEntry->is_posted)->toBeTrue()->and(JournalEntry::count())->toBe(2);
    Http::assertNothingSent();
});

it('denies foreign payment history and revoked membership before mounting the table', function (string $change): void {
    $payment = reviewedSupplierPayment($this);
    if ($change === 'foreign') {
        $actor = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($actor);
    } else {
        $actor = $this->paymentReviewChecker->load('currentTeam', 'teams');
        $this->paymentReviewTeam->users()->detach($actor);
    }
    $this->actingAs($actor);
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $this->paymentReviewBill, 'pageClass' => EditBill::class])->assertForbidden();
    expect(fn () => app(BillPaymentPostingService::class)->recordForReview($this->paymentReviewBill, $this->paymentReviewData))->toThrow(HttpException::class);
    expect(BillPayment::count())->toBe(1);
})->with(['foreign', 'revoked']);

it('keeps a supplier payment pending when its persisted approval rule has no valid steps', function (): void {
    $payment = reviewedSupplierPayment($this);
    $request = $payment->approvalRequest()->sole();
    $step = $request->steps()->sole();
    $this->paymentReviewRule->update(['steps' => []]);
    $service = app(ApprovalService::class);
    $before = $step->getRawOriginal();

    expect($service->canAct($step, $this->paymentReviewChecker))->toBeFalse();
    expect(fn () => $service->approve($step, $this->paymentReviewChecker))->toThrow(ApprovalDeniedException::class);
    expect($step->fresh()->getRawOriginal())->toBe($before)
        ->and($request->fresh()->status)->toBe('pending')
        ->and($payment->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(1);
});

it('lets a current viewer read payment history while hiding mutation actions', function (): void {
    $payment = reviewedSupplierPayment($this);
    $this->paymentReviewTeam->users()->updateExistingPivot($this->paymentReviewChecker, ['role' => 'viewer']);
    $this->actingAs($this->paymentReviewChecker);
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $this->paymentReviewBill, 'pageClass' => EditBill::class])
        ->assertCanSeeTableRecords([$payment])->assertTableActionHidden('postToLedger', $payment)->assertTableActionHidden('submitForApproval', $payment);
    expect(fn () => app(BillPaymentPostingService::class)->recordForReview($this->paymentReviewBill, $this->paymentReviewData))->toThrow(HttpException::class);
    expect(BillPayment::count())->toBe(1);
});

it('keeps the rejected chain and unacted downstream step when a two-step payment is resubmitted through its history', function (): void {
    $this->paymentReviewRule->update(['steps' => ['manager', 'manager'], 'deadline_days' => 2]);
    $payment = reviewedSupplierPayment($this);
    $firstRequest = $payment->approvalRequest()->sole();
    [$first, $downstream] = $firstRequest->steps()->orderBy('position')->get()->all();
    $book = closureForPaymentDebtLedger($this->paymentReviewTeam->getKey());
    $before = $book();

    $this->actingAs($this->paymentReviewChecker);
    Livewire::test(PendingApprovals::class)->assertCanSeeTableRecords([$first])
        ->assertCanNotSeeTableRecords([$downstream])
        ->callTableAction('reject', $first, data: ['reason' => 'Synthetic settlement reference needs confirmation'])
        ->assertNotified('Step rejected');

    expect($firstRequest->fresh()->status)->toBe('rejected')
        ->and($first->fresh()->decided_by)->toBe($this->paymentReviewChecker->getKey())
        ->and($first->fresh()->reason)->toBe('Synthetic settlement reference needs confirmation')
        ->and($downstream->fresh()->status)->toBe('rejected')
        ->and($downstream->fresh()->decided_by)->toBeNull()
        ->and($book())->toBe($before);

    $this->actingAs($this->paymentReviewMaker);
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $this->paymentReviewBill->fresh(), 'pageClass' => EditBill::class])
        ->callTableAction('submitForApproval', $payment->fresh())->assertNotified('Payment review submission processed');
    $current = $payment->approvalRequest()->sole();
    [$currentFirst, $currentSecond] = $current->steps()->orderBy('position')->get()->all();
    expect($current->getKey())->not->toBe($firstRequest->getKey())
        ->and($firstRequest->fresh()->status)->toBe('rejected')->and($currentSecond->deadline_at)->toBeNull()
        ->and($payment->fresh()->journal_entry_id)->toBeNull()->and($book())->toBe($before);
    $this->travel(1)->day();
    app(ApprovalService::class)->approve($currentFirst, $this->paymentReviewChecker, 'Reviewed posting facts');
    expect($current->fresh()->current_step)->toBe(2)
        ->and($currentSecond->fresh()->deadline_at->toDateString())->toBe(now()->addDays(2)->toDateString())
        ->and($payment->fresh()->approval_status)->toBe('pending')
        ->and(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class)
        ->and($book())->toBe($before);
});

it('requires an accounting role to submit recorded payments and keeps the chain untouched after a membership downgrade', function (): void {
    $payment = reviewedSupplierPayment($this);
    $request = $payment->approvalRequest()->sole();
    $this->paymentReviewTeam->users()->updateExistingPivot($this->paymentReviewChecker->getKey(), ['role' => 'viewer']);
    $this->actingAs($this->paymentReviewChecker);
    $book = closureForPaymentDebtLedger($this->paymentReviewTeam->getKey());
    $before = $book();
    $reviewBefore = $request->getRawOriginal();

    expect(fn () => $payment->submitForApproval())->toThrow(ApprovalDeniedException::class, 'current accounting team role')
        ->and($payment->approvalRequest()->sole()->getRawOriginal())->toBe($reviewBefore)
        ->and($payment->fresh()->journal_entry_id)->toBeNull()
        ->and($book())->toBe($before);
});

it('rolls back the record-and-post table action under review policy and records one settlement below policy threshold', function (): void {
    $book = closureForPaymentDebtLedger($this->paymentReviewTeam->getKey());
    $before = $book();
    Livewire::test(ListBills::class)->callTableAction('recordPaymentAndPost', $this->paymentReviewBill, data: $this->paymentReviewData)
        ->assertNotified('Cannot record payment');
    expect(BillPayment::count())->toBe(0)
        ->and($this->paymentReviewBill->fresh()->amount_due)->toBe('60.02')
        ->and($book())->toBe($before);

    $this->paymentReviewRule->update(['min_amount' => '40.00']);
    Livewire::test(ListBills::class)->callTableAction('recordPaymentAndPost', $this->paymentReviewBill->fresh(), data: $this->paymentReviewData)
        ->assertNotified('Supplier payment recorded and posted');
    $payment = BillPayment::sole();
    expect($payment->journalEntry->is_posted)->toBeTrue()
        ->and($payment->journalEntry->isBalanced())->toBeTrue()
        ->and($payment->approvalRequest()->count())->toBe(0)
        ->and($this->paymentReviewBill->fresh()->amount_due)->toBe('30.01');

    $postedBook = $book();
    expect(fn () => app(BillPaymentPostingService::class)->submitJournalForApproval($payment))
        ->toThrow(DomainException::class, 'Bill payment is already posted')
        ->and(fn () => app(BillPostingService::class)->submitJournalForApproval($this->paymentReviewBill))
        ->toThrow(DomainException::class, 'Bill is already posted')
        ->and($book())->toBe($postedBook);
});

it('shows an excessive payment rejection through Bills without opening a review or creating settlement evidence', function (): void {
    $book = closureForPaymentDebtLedger($this->paymentReviewTeam->getKey());
    $before = $book();
    Livewire::test(ListBills::class)->callTableAction('recordPaymentForReview', $this->paymentReviewBill, data: [
        ...$this->paymentReviewData, 'amount' => '60.03',
    ])->assertNotified('Cannot record payment');
    expect(BillPayment::count())->toBe(0)
        ->and($this->paymentReviewBill->fresh()->amount_due)->toBe('60.02')
        ->and($book())->toBe($before);
});

it('retains approved payment and journal evidence through a cutoff refusal and posts the same settlement once', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-06-02T09:00:00Z'));
    $team = $this->paymentReviewTeam;
    $bill = $this->paymentReviewBill;
    $pk = Currency::query()->firstOrCreate(['code' => 'PKR'], ['name' => 'Pakistani rupee', 'symbol' => 'Rs']);
    $team->forceFill(['accounting_setup' => ['currency' => 'PKR']])->save();
    $accounts = Account::query()->where('team_id', $team->getKey());
    (clone $accounts)->update(['currency_id' => $pk->getKey()]);
    $cash = (clone $accounts)->where('account_number', 1000)->sole();
    $payable = (clone $accounts)->where('account_number', 2000)->sole();
    $equity = (clone $accounts)->where('account_number', 3000)->sole();
    $opening = JournalEntry::factory()->create([
        'team_id' => $team->getKey(), 'user_id' => $this->paymentReviewMaker->getKey(),
        'entry_date' => '2026-05-31', 'entry_type' => 'general', 'memo' => 'Synthetic settlement cash opening',
    ]);
    $opening->lines()->createMany([
        ['account_id' => $cash->getKey(), 'debit_amount' => '101.07', 'credit_amount' => '0.00'],
        ['account_id' => $equity->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '101.07'],
    ]);
    $opening->post();
    $sourceJournal = $bill->journalEntry->load('lines')->toArray();
    $openingJournal = $opening->fresh()->load('lines')->toArray();
    expect($bill->fresh()->amount_due)->toBe('60.02');

    Livewire::test(ListBills::class)->callTableAction('recordPaymentForReview', $bill->fresh(), data: [
        ...$this->paymentReviewData, 'amount' => '23.47', 'reference_number' => 'SYNTHETIC-CUTOFF-AP',
    ])->assertNotified('Supplier payment recorded for review');
    $payment = $bill->payments()->sole();
    $request = $payment->approvalRequest()->sole();
    $step = $request->steps()->sole();
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$step]);
    $this->actingAs($this->paymentReviewChecker);
    Livewire::test(PendingApprovals::class)->assertCanSeeTableRecords([$step])
        ->callTableAction('approve', $step)->assertNotified('Step approved');
    expect($request->fresh()->requested_by)->toBe($this->paymentReviewMaker->getKey())
        ->and($request->fresh()->approved_amount)->toBe('23.47')
        ->and($step->fresh()->decided_by)->toBe($this->paymentReviewChecker->getKey())
        ->and($step->fresh()->decided_at->equalTo(now()))->toBeTrue();

    $this->actingAs($this->paymentReviewMaker);
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $history = fn () => Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $bill->fresh(), 'pageClass' => EditBill::class]);
    $history()->callTableAction('submitGeneratedJournal', $payment->fresh())->assertHasNoActionErrors();
    $draft = JournalEntry::query()->where('generated_source', 'BillPayment:'.$payment->getKey())->sole();
    $journalRequest = $draft->approvalRequest()->sole();
    $journalStep = $journalRequest->steps()->sole();
    $this->actingAs($this->paymentReviewChecker);
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $journalStep)->assertNotified('Step approved');
    $this->actingAs($this->paymentReviewMaker);

    $book = closureForPaymentDebtLedger($team->getKey());
    $approvals = fn (): array => collect([$request, $journalRequest])->map(fn ($review): array => [
        $review->fresh()->getRawOriginal(), $review->steps()->orderBy('id')->get()->map->getRawOriginal()->all(),
    ])->all();
    $controls = fn (string $asOf): array => app(NativeControlReconciliationService::class)->snapshot($asOf);
    $trial = fn (): array => app(GeneralLedgerService::class)->getTrialBalance('2026-06-02')->all();
    $approvalBefore = $approvals();
    $snapshot = fn (): array => [
        $bill->fresh()->getRawOriginal(), $bill->fresh()->amount_due, $payment->fresh()->getRawOriginal(),
        $bill->payments()->count(), $bill->fresh()->amount_paid, $approvals(), $book(), $controls('2026-06-02'), $trial(),
    ];
    $before = $snapshot();
    expect($payment->fresh()->journal_entry_id)->toBeNull()->and($draft->fresh()->is_posted)->toBeFalse()
        ->and($draft->fresh()->isBalanced())->toBeTrue()->and($journalStep->fresh()->decided_by)->toBe($this->paymentReviewChecker->getKey())
        ->and($bill->fresh()->amount_due)->toBe('36.55')->and($bill->fresh()->amount_paid)->toBe('23.47')
        ->and($controls('2026-06-02')['payables']['posted_source_balance'])->toBe('60.02')
        ->and($controls('2026-06-02')['pending_postings']['bill_payments'])->toBe(1);

    $team->forceFill(['books_locked_before' => '2026-06-03'])->save();
    $history()->callTableAction('postToLedger', $payment->fresh())->assertNotified(
        \Filament\Notifications\Notification::make()->title('Cannot post payment')
            ->body('Cannot save journal entry dated 2026-06-02: the books are closed before 2026-06-03.')->danger()
    );
    expect($snapshot())->toBe($before);

    $team->forceFill(['books_locked_before' => null])->save();
    $this->travelTo(new DateTimeImmutable('2026-06-03T16:00:00Z'));
    $history()->assertTableActionVisible('postToLedger', $payment->fresh())
        ->callTableAction('postToLedger', $payment->fresh())->assertNotified('Supplier payment posted');
    $entry = $payment->fresh()->journalEntry;
    expect($entry->getKey())->toBe($draft->getKey())->and($entry->is_posted)->toBeTrue()
        ->and($entry->isBalanced())->toBeTrue()->and($entry->posted_at->equalTo(now()))->toBeTrue()
        ->and($entry->entry_date->toDateString())->toBe('2026-06-02')
        ->and($entry->lines()->where('account_id', $payable->getKey())->sole()->debit_amount)->toBe('23.47')
        ->and($entry->lines()->where('account_id', $cash->getKey())->sole()->credit_amount)->toBe('23.47')
        ->and($approvalBefore)->toBe($approvals())
        ->and($bill->fresh()->amount_due)->toBe('36.55')->and($bill->fresh()->amount_paid)->toBe('23.47')
        ->and($bill->payments()->count())->toBe(1)->and(JournalEntry::count())->toBe(3)
        ->and($bill->journalEntry()->first()->load('lines')->toArray())->toBe($sourceJournal)
        ->and($opening->fresh()->load('lines')->toArray())->toBe($openingJournal);

    $prior = $controls('2026-06-01');
    $current = $controls('2026-06-02');
    $expectedCash = bcsub('101.07', '23.47', 2);
    expect($prior['cash_ledger_balance'])->toBe('101.07')->and($prior['payables']['ledger_balance'])->toBe('60.02')
        ->and($current['cash_ledger_balance'])->toBe($expectedCash)->and($cash->fresh()->balance)->toBe($expectedCash)
        ->and($current['payables']['ledger_balance'])->toBe('36.55')->and($payable->fresh()->balance)->toBe('36.55')
        ->and($current['payables']['posted_source_balance'])->toBe('36.55')->and($current['payables']['variance'])->toBe('0.00')
        ->and($current['pending_postings']['bill_payments'])->toBe(0)->and($current['balances_agree'])->toBeTrue();

    $after = $snapshot();
    $history()->assertTableActionHidden('postToLedger', $payment->fresh());
    expect(app(BillPaymentPostingService::class)->post($payment->fresh())->getKey())->toBe($entry->getKey())
        ->and($snapshot())->toBe($after);
    Http::assertNothingSent();
});

function closureForPaymentDebtLedger(int $teamId): Closure
{
    return fn (): array => [
        Account::query()->where('team_id', $teamId)->orderBy('id')->pluck('balance', 'id')->all(),
        JournalEntry::query()->where('team_id', $teamId)->with('lines')->orderBy('id')->get()->toArray(),
    ];
}

it('rejects a payment reviewer whose accounting membership has expired without creating posting evidence', function (): void {
    $payment = reviewedSupplierPayment($this);
    $step = $payment->approvalRequest()->sole()->steps()->sole();
    $this->paymentReviewTeam->users()->updateExistingPivot($this->paymentReviewChecker->getKey(), ['effective_until' => now()]);
    expect(app(ApprovalService::class)->canAct($step, $this->paymentReviewChecker))->toBeFalse()
        ->and(fn () => app(ApprovalService::class)->approve($step, $this->paymentReviewChecker))->toThrow(ApprovalDeniedException::class)
        ->and($step->fresh()->status)->toBe('pending')
        ->and($payment->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
});

it('blocks cash recording after an accounting assignment expires before the payout is recorded', function (): void {
    $this->paymentReviewTeam->users()->updateExistingPivot($this->paymentReviewChecker->getKey(), ['effective_until' => now()]);
    $this->actingAs($this->paymentReviewChecker->fresh());
    expect(fn () => $this->paymentReviewBill->recordPayment($this->paymentReviewData))
        ->toThrow(DomainException::class, 'current accounting team role')
        ->and(BillPayment::count())->toBe(0)
        ->and($this->paymentReviewBill->fresh()->amount_due)->toBe('60.02')
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
});

it('does not hide a posted payable behind a draft or void status', function (): void {
    $before = $this->paymentReviewBill->fresh()->getRawOriginal();
    expect(fn () => $this->paymentReviewBill->markAsVoid())->toThrow(DomainException::class, 'posted bill cannot be made draft or void')
        ->and($this->paymentReviewBill->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
});

it('shows that an ordinary synthetic supplier review could not be submitted when the request write is refused', function (): void {
    $payment = $this->paymentReviewBill->recordPayment($this->paymentReviewData);
    $before = [$payment->fresh()->getRawOriginal(), $this->paymentReviewBill->fresh()->getRawOriginal()];
    ApprovalRequest::creating(static fn (): bool => false);

    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $this->paymentReviewBill->fresh(), 'pageClass' => EditBill::class])
        ->callTableAction('submitForApproval', $payment)
        ->assertNotified('Cannot submit payment')->assertNotNotified('Payment review submission processed');

    expect([$payment->fresh()->getRawOriginal(), $this->paymentReviewBill->fresh()->getRawOriginal()])->toBe($before)
        ->and($payment->approvalRequest()->exists())->toBeFalse()
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
});

it('fails closed at submission and posting when pilot review is mandatory and no matching rule exists', function (string $change): void {
    config(['finance-suite.require_supplier_payment_review' => true]);
    $payment = $this->paymentReviewBill->recordPayment($this->paymentReviewData);
    match ($change) {
        'inactive' => $this->paymentReviewRule->update(['is_active' => false]),
        'threshold' => $this->paymentReviewRule->update(['min_amount' => '500.00']),
    };

    expect(fn () => $payment->submitForApproval())->toThrow(ApprovalDeniedException::class, 'active independent supplier payment review rule');
    expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class, 'active independent supplier payment review rule');
    expect($payment->approvalRequest()->exists())->toBeFalse()
        ->and($payment->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(1);
    Http::assertNothingSent();
})->with(['inactive', 'threshold']);

it('enforces independent pilot review even when the recorder is the workspace owner and holds the reviewer role', function (): void {
    config(['finance-suite.require_supplier_payment_review' => true]);
    $this->paymentReviewMaker->assignRole('manager');
    $payment = reviewedSupplierPayment($this);
    $step = $payment->approvalRequest()->sole()->steps()->sole();
    $service = app(ApprovalService::class);

    expect($service->canAct($step, $this->paymentReviewMaker))->toBeFalse();
    expect(fn () => $service->approve($step, $this->paymentReviewMaker))->toThrow(ApprovalDeniedException::class);
    expect($step->fresh()->status)->toBe('pending');
    $service->approve($step, $this->paymentReviewChecker);
    $post = app(BillPaymentPostingService::class)->post($payment);

    expect($payment->fresh()->approved_by)->toBe($this->paymentReviewChecker->getKey())
        ->and($post->is_posted)->toBeTrue()
        ->and(app(BillPaymentPostingService::class)->post($payment)->getKey())->toBe($post->getKey())
        ->and(JournalEntry::count())->toBe(2);
    Http::assertNothingSent();
});

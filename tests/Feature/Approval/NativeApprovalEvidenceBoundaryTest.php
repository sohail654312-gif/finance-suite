<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OutboundPayment;
use App\Models\User;
use App\Notifications\ApprovalRequestedNotification;
use App\Services\ApprovalCandidateSnapshot;
use App\Services\ApprovalService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Notification::fake();
    $this->approvalMaker = User::factory()->create();
    $this->approvalTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->approvalMaker);
    $this->approvalMaker->refresh();
    $this->actingAs($this->approvalMaker);
    setPermissionsTeamId($this->approvalTeam->getKey());
    $this->approvalChecker = User::factory()->create(['current_team_id' => $this->approvalTeam->getKey()]);
    $this->approvalTeam->users()->attach($this->approvalChecker, ['role' => 'accountant']);
    Role::findOrCreate('manager', 'web');
    $this->approvalChecker->assignRole('manager');
    $this->approvalPolicy = ApprovalRule::create([
        'team_id' => $this->approvalTeam->getKey(), 'approvable_type' => 'Bill',
        'min_amount' => '10.00', 'steps' => ['manager'], 'is_active' => true,
    ]);
    $this->approvalBill = Bill::factory()->create([
        'team_id' => $this->approvalTeam->getKey(), 'total_amount' => '100.01', 'approval_status' => 'draft',
    ]);
    $this->approvalBill->submitForApproval();
    $this->approvalRequest = $this->approvalBill->approvalRequest()->firstOrFail();
    $this->approvalStep = $this->approvalRequest->steps()->firstOrFail();
});

it('records exact persisted evidence and the server authenticated submitter', function (): void {
    expect($this->approvalRequest->requested_by)->toBe($this->approvalMaker->getKey())
        ->and($this->approvalRequest->approved_amount)->toBe('100.01')
        ->and($this->approvalRequest->currency)->toBeNull()
        ->and($this->approvalRequest->candidate_snapshot['source_id'])->toBe((string) $this->approvalBill->getKey())
        ->and($this->approvalRequest->candidate_snapshot['policy']['id'])->toBe((string) $this->approvalPolicy->getKey());
    app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker);
    expect($this->approvalBill->fresh()->approval_status)->toBe('approved')
        ->and($this->approvalBill->fresh()->approved_by)->toBe($this->approvalChecker->getKey());
    app(ApprovalService::class)->assertApproved($this->approvalBill->fresh());
});

it('denies changed persisted source or policy facts even with cached request relations', function (string $change): void {
    $this->approvalStep->load('request.approvable', 'request.rule');
    match ($change) {
        'amount' => DB::table('bills')->where('bill_id', $this->approvalBill->getKey())->update(['total_amount' => '100.02']),
        'date' => DB::table('bills')->where('bill_id', $this->approvalBill->getKey())->update(['bill_date' => '2026-01-03']),
        'policy' => $this->approvalPolicy->update(['steps' => ['manager', 'manager']]),
        'rule amount' => $this->approvalPolicy->update(['min_amount' => '9.99']),
        'line' => $this->approvalBill->items()->create(['description' => 'Unreviewed line', 'quantity' => 1, 'unit_price' => '1.00']),
    };
    expect(app(ApprovalService::class)->canAct($this->approvalStep, $this->approvalChecker))->toBeFalse();
    expect(fn () => app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker))->toThrow(ApprovalDeniedException::class);
    expect($this->approvalStep->fresh()->status)->toBe('pending')
        ->and($this->approvalRequest->fresh()->status)->toBe('pending')
        ->and($this->approvalBill->fresh()->approval_status)->toBe('pending');
})->with(['amount', 'date', 'policy', 'rule amount', 'line']);

it('rechecks persisted reviewer membership and scoped roles instead of cached authority', function (string $change): void {
    $this->approvalChecker->load('roles', 'teams');
    match ($change) {
        'membership' => $this->approvalTeam->users()->detach($this->approvalChecker),
        'role' => DB::table('model_has_roles')->where('model_id', $this->approvalChecker->getKey())->delete(),
        'selection' => DB::table('users')->where('id', $this->approvalChecker->getKey())->update(['current_team_id' => null]),
        'pivot team' => DB::table('model_has_roles')->where('model_id', $this->approvalChecker->getKey())->update(['team_id' => 999999]),
    };
    expect(fn () => app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker))->toThrow(ApprovalDeniedException::class);
    expect($this->approvalStep->fresh()->status)->toBe('pending')->and($this->approvalBill->fresh()->approval_status)->toBe('pending');
})->with(['membership', 'role', 'selection', 'pivot team']);

it('denies the submitter even when the submitter holds the reviewer role', function (): void {
    $this->approvalMaker->assignRole('manager');
    expect(fn () => app(ApprovalService::class)->approve($this->approvalStep, $this->approvalMaker))->toThrow(ApprovalDeniedException::class);
});

it('replaces a changed pending submission without authorizing the historical chain', function (): void {
    $this->approvalBill->update(['total_amount' => '101.01']);
    $this->approvalBill->submitForApproval();
    $current = $this->approvalBill->approvalRequest()->firstOrFail();
    expect($current->getKey())->not->toBe($this->approvalRequest->getKey())
        ->and($current->approved_amount)->toBe('101.01')
        ->and($this->approvalRequest->fresh()->status)->toBe('rejected');
    expect(fn () => app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker))->toThrow(ApprovalDeniedException::class);
    app(ApprovalService::class)->approve($current->steps()->firstOrFail(), $this->approvalChecker);
    expect($this->approvalBill->fresh()->approval_status)->toBe('approved');
});

it('does not accept forged approval flags or a direct approval shortcut', function (): void {
    $this->approvalBill->update(['approval_status' => 'approved', 'approved_by' => $this->approvalChecker->getKey(), 'approved_at' => now()]);
    expect(fn () => app(ApprovalService::class)->assertApproved($this->approvalBill->fresh()))->toThrow(ApprovalDeniedException::class)
        ->and(fn () => $this->approvalBill->fresh()->markApproved())->toThrow(ApprovalDeniedException::class);
    expect($this->approvalRequest->fresh()->status)->toBe('pending');
});

it('denies duplicate decisions with a stale step instance', function (): void {
    $stale = $this->approvalStep->fresh();
    app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker);
    expect(fn () => app(ApprovalService::class)->reject($stale, $this->approvalChecker, 'Stale decision'))->toThrow(ApprovalDeniedException::class);
    expect($this->approvalBill->fresh()->approval_status)->toBe('approved');
});

it('does not authorize a stale source after its approved financial facts change', function (): void {
    $stale = $this->approvalBill->fresh();
    app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker);
    DB::table('bills')->where('bill_id', $stale->getKey())->update(['total_amount' => '100.02']);
    expect(fn () => app(ApprovalService::class)->assertApproved($stale))->toThrow(ApprovalDeniedException::class);
});

it('requires resubmission for unsnapshotted historical approval', function (): void {
    DB::table('approval_requests')->where('id', $this->approvalRequest->getKey())->update(['candidate_snapshot' => null, 'candidate_fingerprint' => null, 'status' => 'approved']);
    expect(fn () => app(ApprovalService::class)->assertApproved($this->approvalBill->fresh()))->toThrow(ApprovalDeniedException::class);
    $this->approvalBill->submitForApproval();
    expect(ApprovalRequest::count())->toBe(2)->and($this->approvalBill->fresh()->approval_status)->toBe('pending');
});

it('protects submitted evidence through ordinary and quiet persistence', function (string $method): void {
    $request = $this->approvalRequest->fresh();
    $request->approved_amount = '999.99';
    expect(fn () => $request->{$method}())->toThrow(ApprovalDeniedException::class);
    expect($request->fresh()->approved_amount)->toBe('100.01');
})->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('rejects unauthenticated and stale team submissions before creating evidence', function (string $change): void {
    $bill = Bill::factory()->create(['team_id' => $this->approvalTeam->getKey(), 'total_amount' => '100.00']);
    if ($change === 'anonymous') {
        auth()->logout();
    } else {
        DB::table('users')->where('id', $this->approvalMaker->getKey())->update(['current_team_id' => null]);
    }
    expect(fn () => $bill->submitForApproval())->toThrow(ApprovalDeniedException::class);
    expect(ApprovalRequest::count())->toBe(1);
})->with(['anonymous', 'selection']);

it('binds invoice and journal approval to their persisted accounting lines', function (string $kind): void {
    if ($kind === 'Invoice') {
        $source = Invoice::factory()->create(['team_id' => $this->approvalTeam->getKey(), 'total_amount' => '100.01']);
        $line = $source->items()->create(['description' => 'Reviewed invoice line', 'quantity' => 1, 'unit_price' => '100.01']);
    } else {
        $source = JournalEntry::factory()->create(['team_id' => $this->approvalTeam->getKey(), 'user_id' => $this->approvalMaker->getKey()]);
        $debit = Account::factory()->create(['team_id' => $this->approvalTeam->getKey()]);
        $credit = Account::factory()->create(['team_id' => $this->approvalTeam->getKey()]);
        $line = $source->lines()->create(['account_id' => $debit->getKey(), 'debit_amount' => '100.01', 'credit_amount' => '0.00']);
        $source->lines()->create(['account_id' => $credit->getKey(), 'credit_amount' => '100.01', 'debit_amount' => '0.00']);
    }
    ApprovalRule::create(['team_id' => $this->approvalTeam->getKey(), 'approvable_type' => $kind,
        'min_amount' => '100.01', 'steps' => ['manager'], 'is_active' => true]);
    $source->refresh()->submitForApproval();
    $request = $source->approvalRequest()->firstOrFail();
    expect($request->approved_amount)->toBe('100.01')->and($request->currency)->toBeNull();
    app(ApprovalService::class)->approve($request->steps()->firstOrFail(), $this->approvalChecker);
    $line->newQuery()->whereKey($line->getKey())->update(['description' => 'Unreviewed line revision']);
    expect(fn () => app(ApprovalService::class)->assertApproved($source))->toThrow(ApprovalDeniedException::class);
})->with(['Invoice', 'JournalEntry']);

it('resolves notification recipients from persisted team roles without ambient queue context', function (string $change): void {
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    if ($change === 'selection') {
        $this->approvalChecker->forceFill(['current_team_id' => $other->getKey()])->save();
    } elseif ($change === 'membership') {
        $this->approvalTeam->users()->detach($this->approvalChecker);
    } elseif ($change === 'expired') {
        DB::table('team_user')->where('team_id', $this->approvalTeam->id)->where('user_id', $this->approvalChecker->id)
            ->update(['effective_until' => now()]);
    } elseif ($change === 'inactive') {
        DB::table('team_user')->where('team_id', $this->approvalTeam->id)->where('user_id', $this->approvalChecker->id)
            ->update(['status' => 'inactive']);
    } else {
        DB::table('model_has_roles')->where('model_id', $this->approvalChecker->getKey())->update(['team_id' => $other->getKey()]);
    }
    auth()->logout();
    setPermissionsTeamId(null);
    Notification::fake();
    ApprovalRequestedNotification::dispatchToRole($this->approvalStep, $this->approvalTeam->getKey());
    if ($change === 'selection') {
        Notification::assertSentTo($this->approvalChecker, ApprovalRequestedNotification::class);
    } else {
        Notification::assertNotSentTo($this->approvalChecker, ApprovalRequestedNotification::class);
    }
})->with(['selection', 'membership', 'role team', 'expired', 'inactive']);

it('denies an unsaved bill edit and retains the original reviewable evidence', function (): void {
    $service = app(ApprovalService::class);
    $this->approvalBill->total_amount = '106.01';
    expect(fn () => $service->submit($this->approvalBill))->toThrow(ApprovalDeniedException::class, 'Save the document');
    expect($this->approvalBill->fresh()->total_amount)->toBe('100.01')
        ->and($this->approvalRequest->fresh()->approved_amount)->toBe('100.01')
        ->and($this->approvalRequest->fresh()->status)->toBe('pending')
        ->and($this->approvalBill->approvalRequest()->count())->toBe(1);
    $service->approve($this->approvalStep, $this->approvalChecker);
    $service->assertApproved($this->approvalBill->fresh());
    expect($this->approvalRequest->fresh()->status)->toBe('approved')
        ->and($this->approvalBill->fresh()->approved_by)->toBe($this->approvalChecker->getKey())
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('does not authorize a completed legacy header when its independent approval step is missing', function (): void {
    $service = app(ApprovalService::class);
    $service->approve($this->approvalStep, $this->approvalChecker);
    // A disposable fixture for an imported, incomplete historical chain.
    DB::table('approval_steps')->where('id', $this->approvalStep->id)->delete();
    $before = $this->approvalRequest->fresh()->getRawOriginal();

    expect(fn () => $service->assertApproved($this->approvalBill->fresh()))->toThrow(ApprovalDeniedException::class, 'The approval chain is incomplete.')
        ->and($this->approvalRequest->fresh()->getRawOriginal())->toBe($before)
        ->and($this->approvalBill->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::count())->toBe(0);
});

it('does not decide an approval once its reviewable source has been deleted', function (): void {
    $this->approvalBill->delete();
    $service = app(ApprovalService::class);
    expect($service->canAct($this->approvalStep, $this->approvalChecker))->toBeFalse()
        ->and(fn () => $service->approve($this->approvalStep, $this->approvalChecker))
        ->toThrow(ApprovalDeniedException::class, 'The approval source no longer exists.')
        ->and($this->approvalStep->fresh()->status)->toBe('pending')
        ->and($this->approvalRequest->fresh()->status)->toBe('pending')
        ->and(JournalEntry::count())->toBe(0);
});

it('requires a persisted supported source and recorded payout currency before generating approval evidence', function (): void {
    $service = app(ApprovalService::class);
    $snapshots = app(ApprovalCandidateSnapshot::class);
    $invalid = (new OutboundPayment())->setRawAttributes(['currency' => 'unrecorded'], sync: true);

    expect(fn () => $service->assertApproved(new Bill()))->toThrow(ApprovalDeniedException::class, 'Approval requires a persisted document.')
        ->and(fn () => $snapshots->currency($invalid))->toThrow(ApprovalDeniedException::class, 'The payment requires its persisted ISO currency.')
        ->and(fn () => $snapshots->amount($this->approvalChecker))->toThrow(ApprovalDeniedException::class)
        ->and(fn () => $snapshots->capture($this->approvalChecker, $this->approvalPolicy))->toThrow(ApprovalDeniedException::class)
        ->and(ApprovalRequest::count())->toBe(1)->and(JournalEntry::count())->toBe(0);
});

it('requires re-review when a formerly authorized reviewer is no longer in the workspace', function (): void {
    $service = app(ApprovalService::class);
    $service->approve($this->approvalStep, $this->approvalChecker);
    $before = $this->approvalRequest->fresh()->getRawOriginal();
    $this->approvalTeam->users()->detach($this->approvalChecker);

    expect(fn () => $service->assertApproved($this->approvalBill->fresh()))
        ->toThrow(ApprovalDeniedException::class, 'The approval chain requires independent authorized reviewers.')
        ->and($this->approvalRequest->fresh()->getRawOriginal())->toBe($before)
        ->and($this->approvalStep->fresh()->status)->toBe('approved')
        ->and(JournalEntry::count())->toBe(0);
});

it('does not send an approval request for a step already decided', function (): void {
    app(ApprovalService::class)->approve($this->approvalStep, $this->approvalChecker);
    Notification::fake();
    ApprovalRequestedNotification::dispatchToRole($this->approvalStep, $this->approvalTeam->id);
    Notification::assertNothingSent();
});

it('exposes the amount of an unsent provider instruction for legacy review without making a request', function (): void {
    Http::preventStrayRequests();
    $instruction = new OutboundPayment(['amount' => '124.25',
        'status' => OutboundPayment::STATUS_PENDING_APPROVAL]);
    expect($instruction->approvalAmount())->toBe(124.25)
        ->and($instruction->status)->toBe('pending_approval')
        ->and($instruction->sent_at)->toBeNull()->and($instruction->exists)->toBeFalse();
    Http::assertNothingSent();
});

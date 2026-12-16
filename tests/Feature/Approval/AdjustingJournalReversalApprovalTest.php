<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Team;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

function reversalReviewer(Team $team, string $membership = 'accountant'): User
{
    $user = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($user, ['role' => $membership]);
    $user->assignRole('manager');

    return $user;
}

function adjustingReversalRule(Team $team): ApprovalRule
{
    return ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '10.00', 'steps' => ['manager'], 'is_active' => true]);
}

beforeEach(function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->preparer = $owner->fresh();
    $this->actingAs($this->preparer);
    setPermissionsTeamId($this->team->getKey());
    Role::findOrCreate('manager', 'web');
    $this->preparer->assignRole('manager');
    $this->recorder = reversalReviewer($this->team);
    $this->reviewer = reversalReviewer($this->team);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->team);

    $this->debit = Account::factory()->create(['team_id' => $this->team->getKey(), 'normal_balance' => 'debit', 'balance' => 0]);
    $this->credit = Account::factory()->create(['team_id' => $this->team->getKey(), 'normal_balance' => 'credit', 'balance' => 0]);
    $this->original = JournalEntry::factory()->create([
        'team_id' => $this->team->getKey(), 'user_id' => $this->recorder->getKey(),
        'entry_date' => today()->subDay(), 'entry_type' => 'adjusting', 'entry_number' => 'ADJ-001',
        'reference_number' => 'ACCRUAL-001', 'cash_flow_activity' => 'operating',
    ]);
    $this->original->lines()->createMany([
        ['account_id' => $this->debit->getKey(), 'debit_amount' => '10.01', 'credit_amount' => '0.00', 'department' => 'Operations'],
        ['account_id' => $this->credit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '10.01', 'cost_center' => 'Central'],
    ]);
    $this->original->post();
});

it('reviews and posts the same compensating journal through the native table actions', function (): void {
    adjustingReversalRule($this->team);
    $original = $this->original->getRawOriginal();
    $originalLines = $this->original->lines()->orderBy('id')->get()->map->getRawOriginal()->all();
    expect(fn () => $this->original->reverse())->toThrow(ApprovalDeniedException::class);
    expect(JournalEntry::count())->toBe(1);

    Livewire::test(ListJournalEntries::class)
        ->callTableAction('submitReversalForApproval', $this->original)
        ->assertHasNoActionErrors();
    $draft = JournalEntry::query()->whereNotNull('generated_source')->sole();
    $request = $draft->approvalRequest()->sole();
    $step = $request->steps()->sole();
    expect($draft->generated_source)->toBe('JournalEntry:'.$this->original->getKey())
        ->and($draft->is_posted)->toBeFalse()
        ->and($draft->isBalanced())->toBeTrue()
        ->and($draft->reference_number)->toBe('ADJ-001')
        ->and($draft->memo)->toContain('ACCRUAL-001')
        ->and($request->status)->toBe('pending')
        ->and($request->approved_amount)->toBe('10.01')
        ->and($this->original->submitReversalForApproval()->getKey())->toBe($draft->getKey());
    expect($draft->approvalRequest()->count())->toBe(1);
    expect(fn () => $draft->post())->toThrow(DomainException::class, 'source document');
    expect(fn () => $this->original->reverse())->toThrow(ApprovalDeniedException::class);
    expect($this->original->reversal()->exists())->toBeFalse()
        ->and($this->debit->fresh()->balance)->toBe('10.01');

    $service = app(ApprovalService::class);
    foreach ([$this->preparer, $this->recorder, reversalReviewer($this->team, 'viewer')] as $excluded) {
        expect(fn () => $service->approve($step, $excluded))->toThrow(ApprovalDeniedException::class);
    }

    $this->actingAs($this->reviewer);
    $reviewPage = Livewire::test(PendingApprovals::class)->mountTableAction('approve', $step);
    expect($reviewPage->instance()->getMountedAction()?->getModalDescription())
        ->toContain('Reversal of ADJ-001', 'ACCRUAL-001', 'debit 0.00, credit 10.01', 'debit 10.01, credit 0.00');
    $reviewPage->callMountedAction()->assertHasNoActionErrors();
    expect($request->fresh()->status)->toBe('approved')->and($draft->fresh()->is_posted)->toBeFalse();

    $this->actingAs($this->preparer);
    Livewire::test(ListJournalEntries::class)->callTableAction('reverse', $this->original)->assertHasNoActionErrors();
    $this->original->reverse();
    expect($this->original->reversal()->sole()->getKey())->toBe($draft->getKey())
        ->and($draft->fresh()->is_posted)->toBeTrue()
        ->and($draft->fresh()->cash_flow_activity)->toBe('operating')
        ->and($step->fresh()->decided_by)->toBe($this->reviewer->getKey())
        ->and($this->debit->fresh()->balance)->toBe('0.00')
        ->and($this->credit->fresh()->balance)->toBe('0.00')
        ->and($this->original->fresh()->getRawOriginal())->toBe($original)
        ->and($this->original->lines()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($originalLines);
    $lines = $draft->lines()->orderBy('id')->get();
    expect($lines->pluck('account_id')->all())->toBe([$this->debit->getKey(), $this->credit->getKey()])
        ->and($lines->pluck('debit_amount')->all())->toBe(['0.00', '10.01'])
        ->and($lines->pluck('credit_amount')->all())->toBe(['10.01', '0.00'])
        ->and($lines[0]->department)->toBe('Operations')
        ->and($lines[1]->cost_center)->toBe('Central')
        ->and(JournalEntry::count())->toBe(2);
});

it('requires fresh approval when the policy or reversal date changes', function (): void {
    $policy = adjustingReversalRule($this->team);
    $draft = $this->original->submitReversalForApproval();
    $service = app(ApprovalService::class);
    $service->approve($draft->approvalRequest()->sole()->steps()->sole(), $this->reviewer);

    $policy->update(['min_amount' => '10.01']);
    expect(fn () => $this->original->reverse())->toThrow(ApprovalDeniedException::class);
    $newDate = today()->addDay()->toDateString();
    expect(fn () => $this->original->reverse($newDate))->toThrow(ApprovalDeniedException::class);
    $next = $this->original->submitReversalForApproval($newDate);
    expect($next->getKey())->not->toBe($draft->getKey());
    $service->approve($next->approvalRequest()->sole()->steps()->sole(), $this->reviewer);
    $this->original->reverse($newDate);
    expect($draft->fresh()->is_posted)->toBeFalse()
        ->and($this->original->reversal()->sole()->getKey())->toBe($next->getKey());
});

it('blocks posting after rejection and requires a new decision before posting the resubmitted reversal', function (): void {
    adjustingReversalRule($this->team);
    $draft = $this->original->submitReversalForApproval();
    $rejected = $draft->approvalRequest()->sole();
    $rejectedStep = $rejected->steps()->sole();
    $this->actingAs($this->reviewer);
    Livewire::test(PendingApprovals::class)
        ->callTableAction('reject', $rejectedStep, data: ['reason' => 'Check source period'])
        ->assertHasNoActionErrors();

    $this->actingAs($this->preparer);
    Livewire::test(ListJournalEntries::class)
        ->callTableAction('reverse', $this->original)
        ->assertNotified('Error reversing journal entry');
    expect($rejected->fresh()->status)->toBe('rejected')
        ->and($draft->fresh()->approval_status)->toBe('rejected')
        ->and($this->original->reversal()->exists())->toBeFalse();

    expect($this->original->submitReversalForApproval()->getKey())->toBe($draft->getKey());
    $pending = $draft->approvalRequest()->sole();
    expect($pending->getKey())->not->toBe($rejected->getKey())
        ->and($pending->status)->toBe('pending');
    expect(fn () => $this->original->reverse())->toThrow(ApprovalDeniedException::class);
    expect($draft->fresh()->is_posted)->toBeFalse()
        ->and($this->original->reversal()->exists())->toBeFalse()
        ->and($this->debit->fresh()->balance)->toBe('10.01')
        ->and($this->credit->fresh()->balance)->toBe('10.01');

    app(ApprovalService::class)->approve($pending->steps()->sole(), $this->reviewer);
    $this->original->reverse();
    expect($this->original->reversal()->sole()->getKey())->toBe($draft->getKey())
        ->and($this->debit->fresh()->balance)->toBe('0.00')
        ->and($this->credit->fresh()->balance)->toBe('0.00')
        ->and($rejected->fresh()->status)->toBe('rejected')
        ->and($rejectedStep->fresh()->decided_by)->toBe($this->reviewer->getKey())
        ->and($rejectedStep->fresh()->reason)->toBe('Check source period');
});

it('isolates reversal preparation, decisions and posting by persisted selected team', function (): void {
    adjustingReversalRule($this->team);
    $draft = $this->original->submitReversalForApproval();
    $step = $draft->approvalRequest()->sole()->steps()->sole();
    $outsider = User::factory()->create();
    $other = app(TeamManagementService::class)->createPersonalTeamForUser($outsider);
    $outsider = $outsider->fresh();
    $this->actingAs($outsider);
    Filament::setTenant($other);

    Livewire::test(ListJournalEntries::class)
        ->assertCanNotSeeTableRecords([$this->original, $draft]);
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$step]);
    expect(fn () => $this->original->submitReversalForApproval())->toThrow(HttpException::class);
    expect(fn () => app(ApprovalService::class)->approve($step, $outsider))->toThrow(ApprovalDeniedException::class);
    expect(fn () => $this->original->reverse())->toThrow(HttpException::class);
    expect($this->original->reversal()->exists())->toBeFalse()
        ->and(JournalEntry::count())->toBe(2);
});

it('uses the immediate native reversal when no journal policy applies', function (): void {
    expect(fn () => $this->original->submitReversalForApproval())->toThrow(ApprovalDeniedException::class, 'No journal approval policy applies');
    $before = $this->original->fresh()->load('lines')->toArray();
    Livewire::test(ListJournalEntries::class)
        ->callTableAction('submitReversalForApproval', $this->original)
        ->assertNotified('Cannot submit reversal');
    expect(JournalEntry::count())->toBe(1)
        ->and($this->original->fresh()->load('lines')->toArray())->toBe($before)
        ->and($this->original->approvalRequest()->exists())->toBeFalse()
        ->and($this->debit->fresh()->balance)->toBe('10.01')
        ->and($this->credit->fresh()->balance)->toBe('10.01');

    Livewire::test(ListJournalEntries::class)->callTableAction('reverse', $this->original)->assertHasNoActionErrors();
    $reversal = $this->original->reversal()->sole();
    expect($reversal->is_posted)->toBeTrue()
        ->and($reversal->entry_number)->toBe('REV-'.$this->original->getKey())
        ->and($reversal->generated_source)->toBeNull()
        ->and($reversal->approvalRequest()->exists())->toBeFalse();
    expect(fn () => $this->original->reverse())->toThrow(DomainException::class, 'already reversed');
});

it('rolls back a closed-period posting and reverses exactly once after review for an open date', function (): void {
    adjustingReversalRule($this->team);
    $draft = $this->original->submitReversalForApproval();
    app(ApprovalService::class)->approve($draft->approvalRequest()->sole()->steps()->sole(), $this->reviewer);
    $this->team->forceFill(['books_locked_before' => today()->addDay()->toDateString()])->save();

    expect(fn () => $this->original->reverse())->toThrow(DomainException::class, 'books are closed');
    expect($this->original->reversal()->exists())->toBeFalse()
        ->and($draft->fresh()->is_posted)->toBeFalse()
        ->and($this->debit->fresh()->balance)->toBe('10.01')
        ->and($this->credit->fresh()->balance)->toBe('10.01');

    $openDate = today()->addDay()->toDateString();
    expect(fn () => $this->original->reverse($openDate))->toThrow(ApprovalDeniedException::class);
    $retry = $this->original->submitReversalForApproval($openDate);
    app(ApprovalService::class)->approve($retry->approvalRequest()->sole()->steps()->sole(), $this->reviewer);
    $this->original->reverse($openDate);
    $this->original->reverse($openDate);
    expect($this->original->reversal()->sole()->getKey())->toBe($retry->getKey())
        ->and($draft->fresh()->is_posted)->toBeFalse()
        ->and($retry->fresh()->entry_date->toDateString())->toBe($openDate)
        ->and($this->debit->fresh()->balance)->toBe('0.00')
        ->and($this->credit->fresh()->balance)->toBe('0.00');
});

it('reports a closed journal review submission and rolls back its attempted approval chain', function (): void {
    $draft = JournalEntry::factory()->create([
        'team_id' => $this->team->getKey(), 'user_id' => $this->preparer->getKey(),
        'entry_date' => today()->subDay(), 'entry_type' => 'general', 'entry_number' => 'PERIOD-REVIEW',
    ]);
    $draft->lines()->createMany([
        ['account_id' => $this->debit->getKey(), 'debit_amount' => '11.25', 'credit_amount' => '0.00'],
        ['account_id' => $this->credit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '11.25'],
    ]);
    adjustingReversalRule($this->team);
    $before = $draft->fresh()->load('lines')->toArray();
    $this->team->forceFill(['books_locked_before' => today()->toDateString()])->save();

    Livewire::test(ListJournalEntries::class)
        ->callTableAction('submitForApproval', $draft)
        ->assertNotified('Cannot submit journal');
    expect(ApprovalRequest::count())->toBe(0)->and(ApprovalStep::count())->toBe(0)
        ->and($draft->fresh()->load('lines')->toArray())->toBe($before)
        ->and($this->debit->fresh()->balance)->toBe('10.01')
        ->and($this->credit->fresh()->balance)->toBe('10.01');
});

it('bars a pending review after a policy-free reversal has already posted', function (): void {
    $policy = adjustingReversalRule($this->team);
    $draft = $this->original->submitReversalForApproval();
    $request = $draft->approvalRequest()->sole();
    $step = $request->steps()->sole();

    $policy->update(['is_active' => false]);
    $this->original->reverse();
    $reversal = $this->original->reversal()->sole();
    $policy->update(['is_active' => true]);

    $this->actingAs($this->reviewer);
    Livewire::test(PendingApprovals::class)->assertCanNotSeeTableRecords([$step]);
    expect(fn () => app(ApprovalService::class)->approve($step, $this->reviewer))->toThrow(ApprovalDeniedException::class);
    expect($step->fresh()->decided_by)->toBeNull()
        ->and($draft->fresh()->is_posted)->toBeFalse()
        ->and($this->original->reversal()->sole()->getKey())->toBe($reversal->getKey())
        ->and($this->debit->fresh()->balance)->toBe('0.00')
        ->and($this->credit->fresh()->balance)->toBe('0.00');
});

it('never opens review for a compensating draft if the stored lines disagree with the prepared balanced journal', function (): void {
    adjustingReversalRule($this->team);
    $before = $this->original->fresh()->getRawOriginal();
    $linesBefore = $this->original->lines()->orderBy('id')->get()->map->getRawOriginal()->all();
    $events = JournalEntryLine::getEventDispatcher();
    JournalEntryLine::setEventDispatcher(clone $events);
    try {
        JournalEntryLine::creating(static function (JournalEntryLine $line): void {
            // Simulate a local storage adapter changing one candidate amount.
            if ($line->journalEntry()->value('generated_source') !== null && (float) $line->credit_amount > 0) {
                $line->credit_amount = '10.02';
            }
        });
        expect(fn () => $this->original->submitReversalForApproval())
            ->toThrow(ApprovalDeniedException::class, 'The proposed reversal must be balanced before review.');
    } finally {
        JournalEntryLine::setEventDispatcher($events);
    }

    expect($this->original->fresh()->getRawOriginal())->toBe($before)
        ->and($this->original->lines()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($linesBefore)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and(ApprovalRequest::query()->count())->toBe(0);
});

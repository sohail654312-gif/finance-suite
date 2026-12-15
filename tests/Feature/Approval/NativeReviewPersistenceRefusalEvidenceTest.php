<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->reviewTeam = $team;
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $this->draftForReview = Invoice::factory()->create([
        'team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'total_amount' => '60.00', 'payment_status' => 'pending', 'approval_status' => 'pending',
    ]);
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'Invoice',
        'min_amount' => '1.00', 'steps' => ['manager'], 'is_active' => true]);
});

it('reports a declined synthetic review request without any false submission from the invoice editor', function (): void {
    ApprovalRequest::creating(static fn (): bool => false);
    $before = $this->draftForReview->fresh()->getRawOriginal();

    Livewire::test(ListInvoices::class)
        ->callAction(TestAction::make('submitForApproval')->table($this->draftForReview))
        ->assertNotified('Cannot submit invoice')->assertNotNotified('Approval submission processed');
    expect($this->draftForReview->fresh()->getRawOriginal())->toBe($before)
        ->and(ApprovalRequest::count())->toBe(0)
        ->and(ApprovalStep::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

it('rolls back all synthetic review evidence when a step or source status cannot be saved', function (string $stage): void {
    $expected = match ($stage) {
        'step' => 'The review step could not be recorded.',
        'source' => 'The document review status could not be recorded.',
    };
    if ($stage === 'step') {
        ApprovalStep::creating(static fn (): bool => false);
    } else {
        Invoice::saving(static fn (): bool => false);
    }
    $before = $this->draftForReview->fresh()->getRawOriginal();

    expect(fn () => $this->draftForReview->submitForApproval())->toThrow(ApprovalDeniedException::class, $expected)
        ->and($this->draftForReview->fresh()->getRawOriginal())->toBe($before)
        ->and(ApprovalRequest::count())->toBe(0)
        ->and(ApprovalStep::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Notification::assertNothingSent();
    Http::assertNothingSent();
})->with(['step', 'source']);

it('keeps the recorded review pending if it cannot be closed before a replacement request', function (): void {
    $this->draftForReview->submitForApproval();
    $original = $this->draftForReview->approvalRequest()->sole();
    $step = $original->steps()->sole();
    $before = [$original->fresh()->getRawOriginal(), $step->fresh()->getRawOriginal()];
    $this->draftForReview->update(['total_amount' => '70.00']);
    ApprovalRequest::updating(static fn (ApprovalRequest $request): ?bool => $request->isDirty('status') ? false : null);

    expect(fn () => $this->draftForReview->submitForApproval())->toThrow(ApprovalDeniedException::class, 'prior review could not be closed')
        ->and([$original->fresh()->getRawOriginal(), $step->fresh()->getRawOriginal()])->toBe($before)
        ->and(ApprovalRequest::count())->toBe(1)
        ->and(ApprovalStep::count())->toBe(1)
        ->and($this->draftForReview->fresh()->total_amount)->toBe('70.00')
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('leaves the existing synthetic review untouched when a decision cannot finish persisting', function (string $stage, string $message): void {
    if (in_array($stage, ['deadline', 'advance'], true)) {
        ApprovalRule::sole()->update(['steps' => ['manager', 'finance-checker'], 'deadline_days' => 2]);
    }
    $this->draftForReview->submitForApproval();
    $request = $this->draftForReview->approvalRequest()->sole();
    $step = $request->steps()->where('position', 1)->sole();
    $reader = User::factory()->create(['current_team_id' => $this->reviewTeam->getKey()]);
    $this->reviewTeam->users()->attach($reader, ['role' => 'accountant']);
    setPermissionsTeamId($this->reviewTeam->getKey());
    Role::findOrCreate('manager', 'web');
    $reader->assignRole('manager');
    $this->actingAs($reader->fresh());
    Notification::fake();
    $state = fn (): array => [$this->draftForReview->fresh()->getRawOriginal(), $request->fresh()->getRawOriginal(),
        $request->steps()->orderBy('position')->get()->map(fn (ApprovalStep $row): array => $row->getRawOriginal())->all()];
    $before = $state();

    match ($stage) {
        'step' => ApprovalStep::updating(static fn (ApprovalStep $row): ?bool => $row->isDirty('status') ? false : null),
        'deadline' => ApprovalStep::updating(static fn (ApprovalStep $row): ?bool => $row->isDirty('deadline_at') ? false : null),
        'request reject', 'request approve' => ApprovalRequest::updating(static fn (ApprovalRequest $row): ?bool => $row->isDirty('status') ? false : null),
        'advance' => ApprovalRequest::updating(static fn (ApprovalRequest $row): ?bool => $row->isDirty('current_step') ? false : null),
        'source reject', 'source approve' => Invoice::updating(static fn (Invoice $row): ?bool => $row->isDirty('approval_status') ? false : null),
    };
    $service = app(ApprovalService::class);
    if ($stage === 'step') {
        Livewire::test(PendingApprovals::class)
            ->callAction(TestAction::make('reject')->table($step), data: ['reason' => 'Synthetic decision without a saved row'])
            ->assertNotified('Action denied')->assertNotNotified('Step rejected');
    } else {
        expect(fn () => str_contains($stage, 'reject')
            ? $service->reject($step, $reader, 'Synthetic hold')
            : $service->approve($step, $reader))->toThrow(ApprovalDeniedException::class, $message);
    }

    expect($state())->toBe($before)->and(JournalEntry::count())->toBe(0);
    Notification::assertNothingSent();
    Http::assertNothingSent();
})->with([
    ['step', 'The reviewer decision could not be recorded.'],
    ['request reject', 'The rejected review could not be recorded.'],
    ['source reject', 'The rejected document could not be recorded.'],
    ['deadline', 'The next review step could not be recorded.'],
    ['advance', 'The next review step could not be recorded.'],
    ['request approve', 'The completed review could not be recorded.'],
    ['source approve', 'The approved document could not be recorded.'],
]);

it('does not create an approval request for a synthetic reference record without a financial approval workflow', function (): void {
    $account = Account::factory()->create(['team_id' => $this->reviewTeam->getKey()]);
    $before = $account->fresh()->getRawOriginal();

    expect(fn () => app(ApprovalService::class)->submit($account))
        ->toThrow(ApprovalDeniedException::class, 'does not support approval')
        ->and($account->fresh()->getRawOriginal())->toBe($before)
        ->and(ApprovalRequest::count())->toBe(0)
        ->and(ApprovalStep::count())->toBe(0);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

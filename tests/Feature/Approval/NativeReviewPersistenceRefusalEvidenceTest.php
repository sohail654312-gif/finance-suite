<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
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

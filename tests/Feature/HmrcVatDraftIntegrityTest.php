<?php

declare(strict_types=1);

use App\Filament\App\Resources\HmrcVatReturns\Pages\CreateHmrcVatReturn;
use App\Filament\App\Resources\HmrcVatReturns\Pages\ListHmrcVatReturns;
use App\Models\Company;
use App\Models\HmrcSubmission;
use App\Models\HmrcVatReturn;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->vatCompany = Company::factory()->create();
    $this->vatDraft = HmrcVatReturn::create([
        'company_id' => $this->vatCompany->getKey(), 'period_key' => 'synthetic-quarter',
        'period_from' => '2026-07-01', 'period_to' => '2026-09-30', 'due_date' => '2026-11-07',
        'vat_due_sales' => '4.20', 'vat_reclaimed' => '1.10', 'net_vat_due' => '3.10',
    ])->refresh();
});

it('preserves manually entered draft figures instead of guessing when eligible sources are unavailable', function (): void {
    $before = $this->vatDraft->getRawOriginal();
    expect($this->vatDraft->status)->toBe('draft')
        ->and($this->vatDraft->isEditable())->toBeTrue()
        ->and($this->vatDraft->company->getKey())->toBe($this->vatCompany->getKey())
        ->and(fn () => $this->vatDraft->calculateFromTransactions())->toThrow(DomainException::class, 'verified company-scoped invoice and expense data')
        ->and($this->vatDraft->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});

it('does not calculate from an unsaved or changed draft and preserves the saved amount', function (): void {
    expect(fn () => (new HmrcVatReturn())->calculateFromTransactions())->toThrow(DomainException::class, 'Save or reload');
    $this->vatDraft->net_vat_due = '98.10';
    expect(fn () => $this->vatDraft->calculateFromTransactions())->toThrow(DomainException::class, 'Save or reload')
        ->and($this->vatDraft->fresh()->net_vat_due)->toBe('3.10');
    Http::assertNothingSent();
});

it('rechecks finalisation and submission status after a draft screen was opened', function (string $state): void {
    if ($state === 'finalised') {
        $this->vatDraft->fresh()->update(['finalised' => true]);
        $message = 'current, editable draft';
        expect($this->vatDraft->fresh()->status)->toBe('ready');
    } else {
        $filing = HmrcSubmission::create([
            'company_id' => $this->vatCompany->getKey(), 'submission_type' => 'vat_return',
            'tax_period_from' => '2026-07-01', 'tax_period_to' => '2026-09-30', 'status' => 'draft',
        ]);
        $this->vatDraft->update(['hmrc_submission_id' => $filing->getKey()]);
        $this->vatDraft->load('hmrcSubmission');
        expect($this->vatDraft->isEditable())->toBeTrue();
        $filing->update(['status' => $state]);
        $message = 'editable filing for the same company';
        expect($this->vatDraft->fresh()->status)->toBe($state);
    }
    $before = $this->vatDraft->fresh()->getRawOriginal();
    expect($this->vatDraft->fresh()->isEditable())->toBeFalse()
        ->and(fn () => $this->vatDraft->calculateFromTransactions())->toThrow(DomainException::class, $message)
        ->and($this->vatDraft->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
})->with(['finalised', 'pending', 'submitted', 'accepted']);

it('does not report successful VAT calculation in the panel when sources are unavailable', function (): void {
    $owner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    $this->actingAs($owner->fresh());
    $before = $this->vatDraft->getRawOriginal();

    Livewire::test(ListHmrcVatReturns::class)
        ->callAction(TestAction::make('calculate')->table($this->vatDraft))
        ->assertNotified('VAT return not calculated');
    expect($this->vatDraft->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});

it('keeps the persisted draft isolated from a linked filing under a different company', function (): void {
    $other = Company::factory()->create();
    $filing = HmrcSubmission::create([
        'company_id' => $other->getKey(), 'submission_type' => 'vat_return',
        'tax_period_from' => '2026-07-01', 'tax_period_to' => '2026-09-30', 'status' => 'draft',
    ]);
    $this->vatDraft->update(['hmrc_submission_id' => $filing->getKey()]);
    expect(fn () => $this->vatDraft->calculateFromTransactions())->toThrow(DomainException::class, 'same company')
        ->and($this->vatDraft->fresh()->net_vat_due)->toBe('3.10')->and($filing->fresh()->status)->toBe('draft');
    Http::assertNothingSent();
});

it('stores independent synthetic filing decisions without overwriting VAT draft amounts', function (): void {
    $attributes = [
        'company_id' => $this->vatCompany->getKey(), 'submission_type' => 'vat_return',
        'tax_period_from' => '2026-07-01', 'tax_period_to' => '2026-09-30',
    ];
    $received = HmrcSubmission::create($attributes + ['status' => 'pending']);
    $rejected = HmrcSubmission::create($attributes + ['status' => 'pending']);
    expect($received->isPending())->toBeTrue()->and($rejected->isPending())->toBeTrue();

    $received->markAsSubmitted('synthetic-receipt', ['synthetic' => true]);
    $rejected->markAsRejected('Synthetic validation result');
    expect($received->fresh()->isSubmitted())->toBeTrue()
        ->and($received->fresh()->hmrc_reference)->toBe('synthetic-receipt')
        ->and($received->fresh()->submitted_at)->not->toBeNull()
        ->and($received->fresh()->accepted_at)->toBeNull()
        ->and($rejected->fresh()->isEditable())->toBeTrue()
        ->and($rejected->fresh()->isSubmitted())->toBeFalse()
        ->and($rejected->fresh()->hmrc_reference)->toBeNull()
        ->and($rejected->fresh()->accepted_at)->toBeNull()
        ->and($this->vatDraft->fresh()->net_vat_due)->toBe('3.10');
    Http::assertNothingSent();
});

it('keeps draft and finalised VAT records viewable but provides no filing shortcut', function (bool $finalised): void {
    $owner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    if ($finalised) {
        $this->vatDraft->update(['finalised' => true]);
    }
    $before = $this->vatDraft->fresh()->getRawOriginal();

    Livewire::test(ListHmrcVatReturns::class)->assertCanSeeTableRecords([$this->vatDraft])
        ->assertActionDoesNotExist(TestAction::make('submit')->table($this->vatDraft));

    expect($this->vatDraft->fresh()->getRawOriginal())->toBe($before)
        ->and(HmrcSubmission::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([false, true]);

it('retains a local draft form rather than claiming success when the selected workspace has no configured company', function (): void {
    $owner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    $before = $this->vatDraft->fresh()->getRawOriginal();

    Livewire::test(CreateHmrcVatReturn::class)->fillForm([
        'period_key' => 'unconfigured-synthetic', 'period_from' => '2026-10-01', 'period_to' => '2026-12-31',
        'due_date' => '2027-02-07', 'vat_due_sales' => '2.35',
    ])->call('create')->assertHasFormErrors(['period_key']);

    expect(HmrcVatReturn::query()->count())->toBe(1)
        ->and($this->vatDraft->fresh()->getRawOriginal())->toBe($before)
        ->and(HmrcSubmission::query()->count())->toBe(0);
    Http::assertNothingSent();
});

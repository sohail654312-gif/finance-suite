<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\Periods\Models\AccountingPeriod;
use Liberu\Accounting\PeriodsFilament\AccountingPeriodsFilamentPlugin;
use Liberu\Accounting\PeriodsFilament\Resources\AccountingPeriodResource;
use Liberu\Accounting\PeriodsLivewire\AccountingPeriodsLivewireServiceProvider;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->app->register(AccountingPeriodsLivewireServiceProvider::class, force: true);
});

it('exposes the Accounting Periods Filament and Livewire boundaries', function (): void {
    expect(AccountingPeriodsFilamentPlugin::make()->getId())->toBe('liberu-accounting-periods')
        ->and(AccountingPeriodResource::getModel())->toBe('Liberu\\Accounting\\Periods\\Models\\AccountingPeriod');
});

it('creates a period through Livewire in the authenticated workspace', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $entity = LegalEntity::query()->create([
        'team_id' => $team->getKey(), 'name' => 'Periods Livewire', 'currency_code' => 'GBP', 'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->id, 'name' => 'Livewire Book', 'code' => 'LWB',
        'accounting_basis' => 'accrual', 'is_active' => true,
    ]);

    Livewire::test('module-accounting-periods-periods')
        ->set('bookId', (string) $book->id)
        ->set('startsOn', '2026-02-01')
        ->set('endsOn', '2026-02-28')
        ->call('save')
        ->assertDispatched('period-created');

    $this->assertDatabaseHas('accounting_periods', ['book_id' => $book->id, 'state' => 'open']);
});

it('enforces the same workspace-owner reopening rule through the Livewire action', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $entity = LegalEntity::query()->create([
        'team_id' => $team->getKey(), 'name' => 'Reopen Preview', 'currency_code' => 'GBP', 'accounting_basis' => 'accrual',
    ]);
    $book = Book::query()->create([
        'legal_entity_id' => $entity->getKey(), 'name' => 'Livewire Review Book', 'code' => 'LWR',
        'accounting_basis' => 'accrual', 'is_active' => true,
    ]);
    $period = AccountingPeriod::query()->create([
        'book_id' => $book->getKey(), 'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28', 'state' => 'soft_closed',
    ]);
    $admin = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($admin, ['role' => 'admin']);

    $this->actingAs($admin);
    Livewire::test('module-accounting-periods-periods')
        ->set('state', 'open')->set('reason', 'Correct an accrual')
        ->call('changeState', $period->getKey())->assertForbidden();
    expect($period->fresh()->state->value)->toBe('soft_closed');

    $this->actingAs($owner->fresh());
    Livewire::test('module-accounting-periods-periods')
        ->set('state', 'open')->set('reason', 'Correct an accrual')
        ->call('changeState', $period->getKey())->assertDispatched('period-transitioned');
    $this->assertDatabaseHas('accounting_periods', [
        'id' => $period->getKey(), 'state' => 'open',
        'reopened_by' => (string) $owner->getKey(), 'reopen_reason' => 'Correct an accrual',
    ]);
});

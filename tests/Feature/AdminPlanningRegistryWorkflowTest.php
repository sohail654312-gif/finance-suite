<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\Budgets\Pages\ListBudgets;
use App\Filament\Admin\Resources\Expenses\Pages\ListExpenses;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->planningTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $role = (string) config('filament-shield.super_admin.name', 'super_admin');
    setPermissionsTeamId($this->planningTeam->getKey());
    $owner->assignRole(Role::findOrCreate($role, 'web'));
    $this->planningOwner = $owner->fresh();
    $this->actingAs($this->planningOwner);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->planningTeam, isQuiet: true);
});

it('generates a draft moving average from recorded local lines without approving or posting the budget', function (): void {
    $scope = ['team_id' => $this->planningTeam->getKey()];
    $account = Account::factory()->create($scope + ['account_type' => 'expense', 'normal_balance' => 'debit']);
    $budget = Budget::forceCreate($scope + [
        'account_id' => $account->getKey(), 'start_date' => '2026-11-01', 'end_date' => '2026-12-31',
        'planned_amount' => '90.00', 'description' => 'Synthetic planned cost', 'is_approved' => false,
    ]);
    Transaction::factory()->create($scope + ['account_id' => $account->getKey(), 'transaction_date' => '2026-11-03', 'amount' => '10.03']);
    Transaction::factory()->create($scope + ['account_id' => $account->getKey(), 'transaction_date' => '2026-11-11', 'amount' => '30.07']);
    $before = Transaction::orderBy('transaction_id')->get()->map->getRawOriginal()->all();

    Livewire::test(ListBudgets::class)->assertCanSeeTableRecords([$budget])
        ->callAction(TestAction::make('generate_forecast')->table($budget))->assertHasNoActionErrors();

    $changed = $budget->fresh();
    expect($changed->forecast_amount)->toBe('20.05')
        ->and($changed->forecast_method)->toBe('moving_average')
        ->and($changed->planned_amount)->toBe('90.00')
        ->and($changed->is_approved)->toBeFalse()
        ->and(Transaction::orderBy('transaction_id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows recorded approval labels for each ordinary expense status without changing the record', function (): void {
    $expenses = collect(['pending', 'approved', 'rejected'])->map(fn (string $status): Expense => Expense::create([
        'team_id' => $this->planningTeam->getKey(), 'user_id' => $this->planningOwner->getKey(),
        'date' => '2026-12-12', 'amount' => '22.35', 'description' => 'Synthetic expense '.$status,
        'approval_status' => $status,
    ])->refresh());
    $before = $expenses->map->getRawOriginal()->all();

    Livewire::test(ListExpenses::class)->assertCanSeeTableRecords($expenses->all())
        ->assertSee('Synthetic expense pending')->assertSee('Synthetic expense approved')->assertSee('Synthetic expense rejected');

    expect($expenses->map(fn (Expense $row) => $row->fresh()->getRawOriginal())->all())->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

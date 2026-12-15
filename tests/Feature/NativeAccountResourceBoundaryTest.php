<?php

declare(strict_types=1);

use App\Filament\App\Resources\Accounts\AccountResource;
use App\Filament\App\Resources\Accounts\Pages\CreateAccount;
use App\Filament\App\Resources\Accounts\Pages\EditAccount;
use App\Filament\App\Resources\Accounts\Pages\ListAccounts;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\FinancialStatementService;
use App\Services\TeamManagementService;
use Carbon\Carbon;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->accountUiTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->accountUiOwner = $owner->fresh();
    $this->actingAs($this->accountUiOwner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
});

it('creates a zero balance account for the selected team without accepting an arbitrary owner or cache balance', function (): void {
    Livewire::test(CreateAccount::class)->fillForm(['account_number' => 1000, 'account_name' => 'Cash',
        'account_type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true])
        ->set('data.user_id', 999999)->set('data.team_id', 999999)->set('data.balance', '999.99')->set('data.opening_balance', '999.99')
        ->call('create')->assertHasNoFormErrors();
    $account = Account::sole();
    expect($account->team_id)->toBe($this->accountUiTeam->getKey())->and($account->user_id)->toBe($this->accountUiOwner->getKey())
        ->and($account->balance)->toBe('0.00')->and($account->opening_balance)->toBe('0.00');
});

it('hides foreign accounts and rejects revoked membership on the real resource', function (): void {
    $mine = Account::factory()->create(['team_id' => $this->accountUiTeam->getKey()]);
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $foreign = Account::factory()->create(['team_id' => $other->getKey()]);
    Livewire::test(ListAccounts::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$foreign]);
    Livewire::test(EditAccount::class, ['record' => $foreign->getRouteKey()])->assertNotFound();
    DB::table('users')->where('id', $this->accountUiOwner->getKey())->update(['current_team_id' => $other->getKey()]);
    expect(AccountResource::canCreate())->toBeFalse();
    Livewire::test(EditAccount::class, ['record' => $mine->getRouteKey()])->assertNotFound();
});

it('filters accounts in financial use out of a mixed bulk delete and supports inactivation', function (): void {
    $cash = Account::factory()->create(['team_id' => $this->accountUiTeam->getKey(), 'account_number' => 1000,
        'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => '0.00', 'opening_balance' => '0.00']);
    $capital = Account::factory()->create(['team_id' => $this->accountUiTeam->getKey(), 'account_number' => 3000,
        'account_type' => 'equity', 'normal_balance' => 'credit', 'balance' => '0.00', 'opening_balance' => '0.00']);
    $entry = JournalEntry::factory()->create(['team_id' => $this->accountUiTeam->getKey(), 'cash_flow_activity' => 'financing']);
    $entry->lines()->create(['account_id' => $cash->getKey(), 'debit_amount' => '1.00', 'credit_amount' => '0.00']);
    $entry->lines()->create(['account_id' => $capital->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '1.00']);
    $entry->post();
    $unused = Account::factory()->create(['team_id' => $this->accountUiTeam->getKey()]);
    expect(fn () => $cash->fresh()->deleteQuietly())->toThrow(DomainException::class, 'inactivated');
    Livewire::test(ListAccounts::class)->selectTableRecords([$cash, $unused])
        ->callAction(TestAction::make('delete')->table()->bulk());
    expect($unused->fresh())->toBeNull()->and($cash->fresh())->not->toBeNull();
    Livewire::test(EditAccount::class, ['record' => $cash->getRouteKey()])->fillForm(['is_active' => false, 'account_name' => 'Reviewed cash'])
        ->call('save')->assertHasNoFormErrors();
    expect($cash->fresh()->is_active)->toBeFalse()->and($cash->fresh()->account_name)->toBe('Reviewed cash')
        ->and($cash->fresh()->balance)->toBe('1.00');
});

it('validates account numbers within their team before saving', function (): void {
    Account::factory()->create(['team_id' => $this->accountUiTeam->getKey(), 'account_number' => 1000]);
    Livewire::test(CreateAccount::class)->fillForm(['account_number' => 1000, 'account_name' => 'Duplicate',
        'account_type' => 'asset', 'normal_balance' => 'debit'])->call('create')->assertHasFormErrors(['account_number']);
    expect(Account::count())->toBe(1);
});

it('includes a cash account created through the real form in both balance sheet and cash flow', function (): void {
    Livewire::test(CreateAccount::class)->fillForm(['account_number' => 1011, 'account_name' => 'Petty cash',
        'account_type' => 'cash', 'normal_balance' => 'debit', 'is_active' => true])->call('create')->assertHasNoFormErrors();
    $cash = Account::sole();
    $capital = Account::factory()->create(['team_id' => $this->accountUiTeam->getKey(), 'account_type' => 'equity', 'normal_balance' => 'credit']);
    $entry = JournalEntry::factory()->create(['team_id' => $this->accountUiTeam->getKey(), 'entry_date' => '2026-06-01', 'cash_flow_activity' => 'financing']);
    $entry->lines()->create(['account_id' => $cash->getKey(), 'debit_amount' => '0.01', 'credit_amount' => '0.00']);
    $entry->lines()->create(['account_id' => $capital->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '0.01']);
    $entry->post();
    $service = app(FinancialStatementService::class);
    expect($service->balanceSheet(Carbon::parse('2026-06-30'))['assets']['total'])->toBe('0.01')
        ->and($service->cashFlowStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'))['ending_cash'])->toBe('0.01');
});

it('keeps the original synthetic chart entry when a normal editor save receives an accounting validation refusal', function (): void {
    $account = Account::factory()->create([
        'team_id' => $this->accountUiTeam->getKey(), 'account_number' => 2450,
        'account_name' => 'Synthetic chart original', 'account_type' => 'liability', 'normal_balance' => 'credit',
    ]);
    $before = $account->fresh()->getRawOriginal();
    Account::updating(static function (Account $row): void {
        if ($row->account_name === 'Synthetic pending edit') {
            throw new DomainException('The chart data changed during this synthetic edit.');
        }
    });
    Livewire::test(EditAccount::class, ['record' => $account->getRouteKey()])
        ->fillForm(['account_name' => 'Synthetic pending edit'])
        ->call('save')->assertHasFormErrors(['account_number']);
    expect($account->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
});

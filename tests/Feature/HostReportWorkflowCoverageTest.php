<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Widgets\FinancialDashboard;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->pkr = Currency::factory()->create(['code' => 'PKR', 'symbol' => 'Rs']);
    $this->eur = Currency::factory()->create(['code' => 'EUR', 'symbol' => '€']);
    $this->travelTo(new DateTimeImmutable('2026-01-18T12:00:00Z'));
    $this->administrator = User::factory()->create(['name' => 'Synthetic Finance Administrator']);
    $this->workspace = app(TeamManagementService::class)->createPersonalTeamForUser($this->administrator);
    $this->administrator = $this->administrator->fresh();
    setPermissionsTeamId($this->workspace->getKey());
    $this->administrator->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($this->administrator);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->workspace);
    expect($this->administrator->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();
});

it('renders the admin dashboard totals from existing posted transaction activity for the selected workspace', function (): void {
    $alternate = Team::forceCreate(['user_id' => $this->administrator->getKey(), 'name' => 'Other synthetic workspace', 'personal_team' => false]);
    $revenue = Account::factory()->create(['team_id' => $this->workspace->getKey(), 'account_type' => 'revenue']);
    $expense = Account::factory()->create(['team_id' => $this->workspace->getKey(), 'account_type' => 'expense']);
    $otherRevenue = Account::factory()->create(['team_id' => $alternate->getKey(), 'account_type' => 'revenue']);
    foreach ([
        [$revenue, '2026-01-01', '49.37', 'posted'],
        [$revenue, '2026-01-18', '80.26', 'posted'],
        [$expense, '2026-01-15', '41.37', 'posted'],
        [$revenue, '2025-12-31', '38.16', 'posted'],
        [$revenue, '2026-01-19', '25.24', 'posted'],
        [$revenue, '2026-01-15', '83.26', 'draft'],
        [$otherRevenue, '2026-01-18', '54.21', 'posted'],
    ] as [$account, $date, $amount, $status]) {
        Transaction::factory()->create(['account_id' => $account->getKey(), 'team_id' => $account->team_id,
            'transaction_date' => $date, 'amount' => $amount, 'status' => $status,
            'currency_id' => $account->team_id === $alternate->getKey() || $status === 'draft' ? $this->eur->getKey() : $this->pkr->getKey(), 'exchange_rate' => 1]);
    }

    $snapshot = fn (): array => [
        Transaction::query()->orderBy('transaction_id')->get()->map->getRawOriginal()->all(),
        AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
    ];
    $before = $snapshot();
    Livewire::withoutLazyLoading()->test(FinancialDashboard::class)->assertOk()
        ->assertSee('Total Revenue')->assertSee('PKR 129.63')->assertSee('Total Expenses')->assertSee('PKR 41.37')
        ->assertSee('Net Income')->assertSee('PKR 88.26');
    expect($snapshot())->toBe($before)->and(JournalEntry::count())->toBe(0);
});

it('reads the panel workspace across component refresh without changing the saved workspace', function (): void {
    $alternate = Team::forceCreate(['user_id' => $this->administrator->getKey(), 'name' => 'Other synthetic workspace', 'personal_team' => false]);
    foreach ([[$this->workspace, '129.63', $this->pkr], [$alternate, '54.21', $this->eur]] as [$team, $amount, $currency]) {
        $revenue = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'revenue']);
        Transaction::factory()->create(['account_id' => $revenue->getKey(), 'team_id' => $team->getKey(),
            'transaction_date' => '2026-01-18', 'amount' => $amount, 'status' => 'posted', 'currency_id' => $currency->getKey(), 'exchange_rate' => 1]);
    }
    $saved = (int) $this->administrator->fresh()->current_team_id;
    expect($saved)->toBe((int) $this->workspace->getKey());

    Filament::setTenant($alternate);
    Livewire::withoutLazyLoading()->test(FinancialDashboard::class)->assertOk()
        ->assertSee('EUR 54.21')->assertDontSee('PKR 129.63')->call('$refresh')
        ->assertOk()->assertSee('EUR 54.21')->assertDontSee('PKR 129.63');

    Filament::setTenant($this->workspace);
    Livewire::withoutLazyLoading()->test(FinancialDashboard::class)->assertOk()
        ->assertSee('PKR 129.63')->assertDontSee('EUR 54.21');
    expect((int) $this->administrator->fresh()->current_team_id)->toBe($saved);
});

it('renders the addressed admin workspace on an ordinary dashboard reload', function (): void {
    $alternate = Team::forceCreate(['user_id' => $this->administrator->getKey(), 'name' => 'Other synthetic workspace', 'personal_team' => false]);
    $revenue = Account::factory()->create(['team_id' => $alternate->getKey(), 'account_type' => 'revenue']);
    Transaction::factory()->create(['account_id' => $revenue->getKey(), 'team_id' => $alternate->getKey(),
        'transaction_date' => '2026-01-18', 'amount' => '54.21', 'status' => 'posted', 'currency_id' => $this->eur->getKey(), 'exchange_rate' => 1]);
    Livewire::withoutLazyLoading();

    $alternateDashboard = route('filament.admin.pages.dashboard', ['tenant' => $alternate]);
    Filament::setTenant(null);
    $this->get($alternateDashboard)->assertOk()->assertSee('EUR 54.21');
    Filament::setTenant(null);
    $this->get($alternateDashboard)->assertOk()->assertSee('EUR 54.21');

    $this->get(route('filament.admin.pages.dashboard', ['tenant' => $this->workspace]))
        ->assertOk()->assertSee('0.00')->assertDontSee('EUR 54.21');
    expect((int) $this->administrator->fresh()->current_team_id)->toBe((int) $this->workspace->getKey());
});

it('distinguishes an empty selected workspace from a missing workspace', function (): void {
    Livewire::withoutLazyLoading()->test(FinancialDashboard::class)->assertOk()
        ->assertSee('Total Revenue')->assertSee('0.00')->assertDontSee('Workspace totals unavailable');

    Filament::setTenant(null);
    Livewire::withoutLazyLoading()->test(FinancialDashboard::class)->assertOk()
        ->assertSee('Workspace totals unavailable')->assertDontSee('0.00');
});

it('does not present totals for mixed or unrecorded posted currencies', function (?string $alternateCurrency, string $reason): void {
    $revenue = Account::factory()->create(['team_id' => $this->workspace->getKey(), 'account_type' => 'revenue']);
    foreach ([[$this->pkr, '129.63'], [$alternateCurrency === 'EUR' ? $this->eur : null, '54.21']] as [$currency, $amount]) {
        Transaction::factory()->create(['team_id' => $this->workspace->getKey(), 'account_id' => $revenue->getKey(),
            'transaction_date' => '2026-01-18', 'amount' => $amount, 'status' => 'posted',
            'currency_id' => $currency?->getKey(), 'exchange_rate' => 1]);
    }

    $this->get(route('filament.admin.pages.dashboard', ['tenant' => $this->workspace]))
        ->assertOk()->assertSee($reason)->assertDontSee('183.84')->assertDontSee('PKR 129.63');
})->with([
    ['EUR', 'Posted activity uses multiple currencies'],
    [null, 'Posted activity has an unrecorded currency'],
]);

it('shows persisted actor and dated create change and delete evidence in the admin audit report', function (): void {
    $account = Account::factory()->create(['team_id' => $this->workspace->getKey()]);
    $draft = Transaction::factory()->create(['team_id' => $this->workspace->getKey(), 'account_id' => $account->getKey(),
        'transaction_date' => '2026-01-17', 'status' => 'draft', 'amount' => '27.13']);
    $this->travelTo(new DateTimeImmutable('2026-01-19T10:30:00Z'));
    $draft->update(['amount' => '38.17']);
    $this->travelTo(new DateTimeImmutable('2026-01-20T14:00:00Z'));
    $draft->delete();

    [$created, $changed, $deleted] = AuditLog::query()->whereMorphedTo('auditable', $draft)->orderBy('id')->get()->all();
    expect($created->event)->toBe('created')->and($changed->event)->toBe('updated')->and($deleted->event)->toBe('deleted')
        ->and($changed->user_id)->toBe($this->administrator->getKey())
        ->and(bcadd((string) $changed->old_values['amount'], '0', 2))->toBe('27.13')
        ->and(bcadd((string) $changed->new_values['amount'], '0', 2))->toBe('38.17')
        ->and(bcadd((string) $deleted->old_values['amount'], '0', 2))->toBe('38.17')->and($deleted->new_values)->toBeNull();
    $history = fn (): array => AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $before = $history();

    $page = Livewire::test(ListAuditLogs::class)->assertCanSeeTableRecords([$created, $changed, $deleted])
        ->assertSee('Synthetic Finance Administrator')->assertSee('Transaction');
    $page->filterTable('created_at', ['from' => '2026-01-19', 'until' => '2026-01-19'])
        ->assertCanSeeTableRecords([$changed])->assertCanNotSeeTableRecords([$created, $deleted])
        ->assertSee('updated');
    expect($history())->toBe($before)->and($draft->fresh())->toBeNull()->and(JournalEntry::count())->toBe(0);
});

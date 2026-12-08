<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Widgets\FinancialDashboard;
use App\Models\Account;
use App\Models\AuditLog;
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
            'transaction_date' => $date, 'amount' => $amount, 'status' => $status]);
    }

    $snapshot = fn (): array => [
        Transaction::query()->orderBy('transaction_id')->get()->map->getRawOriginal()->all(),
        AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
    ];
    $before = $snapshot();
    Livewire::withoutLazyLoading()->test(FinancialDashboard::class)->assertOk()
        ->assertSee('Total Revenue')->assertSee('$129.63')->assertSee('Total Expenses')->assertSee('$41.37')
        ->assertSee('Net Income')->assertSee('$88.26');
    expect($snapshot())->toBe($before)->and(JournalEntry::count())->toBe(0);
});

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

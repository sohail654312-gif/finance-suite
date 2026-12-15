<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankConnections\Pages\ListBankConnections;
use App\Filament\App\Resources\BankConnections\Pages\ViewBankConnection;
use App\Models\BankConnection;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PlaidService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['finance-suite.demo' => false]);
    $this->panelOwner = User::factory()->create();
    $this->panelTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->panelOwner);
    $this->connection = BankConnection::factory()->create([
        'team_id' => $this->panelTeam->id, 'user_id' => $this->panelOwner->id,
        'bank_id' => 'plaid', 'status' => 'active', 'plaid_item_id' => 'synthetic-panel-item',
        'plaid_access_token' => 'synthetic-panel-token', 'plaid_cursor' => 'starting-cursor',
    ]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->panelTeam, isQuiet: true);
});

it('shows a successful table sync only after the synthetic bank feed has been stored', function (): void {
    Currency::factory()->create(['code' => 'PKR']);
    $provider = Mockery::mock(PlaidService::class);
    $provider->shouldReceive('syncTransactions')->once()->andReturnUsing(function (BankConnection $connection): array {
        $connection->update(['plaid_cursor' => 'synced-cursor']);

        return ['added' => [['transaction_id' => 'synthetic-panel-payment', 'date' => '2026-12-09',
            'amount' => '16.21', 'iso_currency_code' => 'PKR', 'pending' => false, 'name' => 'Synthetic bank item']],
            'modified' => [], 'removed' => [], 'has_more' => false];
    });
    app()->instance(PlaidService::class, $provider);
    $this->actingAs($this->panelOwner->fresh());

    Livewire::test(ListBankConnections::class)
        ->callAction(TestAction::make('sync_transactions')->table($this->connection))
        ->assertHasNoActionErrors()->assertNotified('Transactions Synced Successfully');
    $transaction = Transaction::sole();
    expect($transaction->amount)->toBe('16.21')
        ->and((int) $transaction->team_id)->toBe((int) $this->panelTeam->id)
        ->and((int) $transaction->bank_connection_id)->toBe((int) $this->connection->id)
        ->and($this->connection->fresh()->plaid_cursor)->toBe('synced-cursor');
    Http::assertNothingSent();
});

it('shows a controlled sync error and preserves the previous cursor', function (): void {
    $provider = Mockery::mock(PlaidService::class);
    $provider->shouldReceive('syncTransactions')->once()->andThrow(new RuntimeException('Synthetic unavailable provider'));
    app()->instance(PlaidService::class, $provider);
    $this->actingAs($this->panelOwner->fresh());

    Livewire::test(ListBankConnections::class)
        ->callAction(TestAction::make('sync_transactions')->table($this->connection))
        ->assertHasNoActionErrors()->assertNotified('Sync Failed');
    expect($this->connection->fresh()->plaid_cursor)->toBe('starting-cursor')->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
});

it('lets a workspace viewer read connection status without bank sync or disconnect actions', function (): void {
    $viewer = User::factory()->create(['current_team_id' => $this->panelTeam->id]);
    $this->panelTeam->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());

    Livewire::test(ListBankConnections::class)->assertCanSeeTableRecords([$this->connection])
        ->assertActionHidden(TestAction::make('sync_transactions')->table($this->connection))
        ->assertActionHidden(TestAction::make('disconnect')->table($this->connection));
    Livewire::test(ViewBankConnection::class, ['record' => $this->connection->getRouteKey()])
        ->assertActionHidden('sync_transactions');
    Http::assertNothingSent();
});

it('keeps the saved cursor and hides synchronization when a bank requires fresh authorization', function (): void {
    $provider = Mockery::mock(PlaidService::class);
    $provider->shouldReceive('syncTransactions')->once()->andThrow(new RuntimeException('User action required'));
    app()->instance(PlaidService::class, $provider);
    $this->actingAs($this->panelOwner->fresh());

    Livewire::test(ViewBankConnection::class, ['record' => $this->connection->getRouteKey()])
        ->callAction('sync_transactions')->assertHasNoActionErrors()->assertNotified('Sync Failed');
    $this->connection->refresh();
    Livewire::test(ListBankConnections::class)->assertCanSeeTableRecords([$this->connection])
        ->assertActionHidden(TestAction::make('sync_transactions')->table($this->connection));
    expect($this->connection->status)->toBe('requires_reauth')
        ->and($this->connection->plaid_cursor)->toBe('starting-cursor')->and(Transaction::count())->toBe(0);
    Http::assertNothingSent();
});

it('does not invite an accountant into an unavailable Plaid continuation', function (): void {
    $this->actingAs($this->panelOwner->fresh());
    $this->mock(PlaidService::class)->shouldNotReceive('createLinkToken');
    Livewire::test(ListBankConnections::class)
        ->assertActionVisible('create')
        ->assertActionHidden('connect_plaid');
    expect(session()->has('plaid_link_token'))->toBeFalse();
    Http::assertNothingSent();
});

it('accepts a synthetic temporary link only for a registered local continuation', function (): void {
    $this->actingAs($this->panelOwner->fresh());
    Route::get('/synthetic-plaid-consent', static fn (): string => 'No provider work')->name('finance.plaid.link');
    Route::getRoutes()->refreshNameLookups();
    $this->mock(PlaidService::class)->shouldReceive('createLinkToken')->once()->with($this->panelOwner->id)
        ->andReturn(['link_token' => 'synthetic-plaid-link']);
    Livewire::test(ListBankConnections::class)->assertActionVisible('connect_plaid')
        ->callAction('connect_plaid')->assertNotified('Ready to Connect')->assertRedirect(route('finance.plaid.link'));
    expect(session('plaid_link_token'))->toBe('synthetic-plaid-link')->and(BankConnection::count())->toBe(1);
    Http::assertNothingSent();
});

it('clears temporary link state and reports failure when the synthetic provider reply is incomplete', function (): void {
    $this->actingAs($this->panelOwner->fresh());
    Route::get('/synthetic-plaid-consent', static fn (): string => 'No provider work')->name('finance.plaid.link');
    Route::getRoutes()->refreshNameLookups();
    session(['plaid_link_token' => 'stale-synthetic-link']);
    $this->mock(PlaidService::class)->shouldReceive('createLinkToken')->once()->andReturn([]);
    Livewire::test(ListBankConnections::class)
        ->callAction('connect_plaid')->assertNotified('Connection Failed');
    expect(session()->has('plaid_link_token'))->toBeFalse()->and(BankConnection::count())->toBe(1);
    Http::assertNothingSent();
});

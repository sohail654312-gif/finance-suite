<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankConnections\Pages\CreateBankConnection;
use App\Filament\App\Resources\BankConnections\Pages\EditBankConnection;
use App\Filament\App\Resources\BankConnections\Pages\ListBankConnections;
use App\Models\BankConnection;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->manualOwner = User::factory()->create();
    $this->manualWorkspace = app(TeamManagementService::class)->createPersonalTeamForUser($this->manualOwner);
    $this->actingAs($this->manualOwner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->manualWorkspace, isQuiet: true);
});

it('lets an authorized accountant create and maintain a manual connection in the selected workspace', function (): void {
    Livewire::test(CreateBankConnection::class)->fillForm([
        'institution_name' => 'Synthetic Clearing Bank', 'bank_id' => 'wise', 'status' => 'pending',
    ])->call('create')->assertHasFormErrors(['bank_id']);
    expect(BankConnection::count())->toBe(0);

    Livewire::test(CreateBankConnection::class)->fillForm([
        'institution_name' => 'Synthetic Clearing Bank', 'bank_id' => 'manual-001', 'status' => 'pending',
    ])->call('create')->assertHasNoFormErrors();
    $connection = BankConnection::sole();
    expect((int) $connection->team_id)->toBe((int) $this->manualWorkspace->id)
        ->and((int) $connection->user_id)->toBe((int) $this->manualOwner->id);
    Livewire::test(EditBankConnection::class, ['record' => $connection->getRouteKey()])
        ->fillForm(['institution_name' => 'Synthetic Clearing Bank Updated'])->call('save')->assertHasNoFormErrors();
    expect($connection->fresh()->institution_name)->toBe('Synthetic Clearing Bank Updated');
    Http::assertNothingSent();
});

it('lets a viewer read a manual connection without exposing edit, create, or delete', function (): void {
    $connection = BankConnection::factory()->create(['team_id' => $this->manualWorkspace->id, 'user_id' => $this->manualOwner->id,
        'bank_id' => 'manual-001', 'plaid_item_id' => null, 'plaid_access_token' => null]);
    $viewer = User::factory()->create(['current_team_id' => $this->manualWorkspace->id]);
    $this->manualWorkspace->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());

    Livewire::test(ListBankConnections::class)->assertCanSeeTableRecords([$connection])
        ->assertActionHidden('connect_plaid')
        ->assertActionHidden(TestAction::make('edit')->table($connection))
        ->assertActionHidden(TestAction::make('delete')->table($connection));
    Livewire::test(CreateBankConnection::class)->assertForbidden();
    Livewire::test(EditBankConnection::class, ['record' => $connection->getRouteKey()])->assertForbidden();
    Http::assertNothingSent();
});

it('preserves manual connections with imported history while allowing removal of a completely unused one', function (): void {
    $attrs = ['team_id' => $this->manualWorkspace->id, 'user_id' => $this->manualOwner->id,
        'plaid_item_id' => null, 'plaid_access_token' => null];
    $history = BankConnection::factory()->create(['bank_id' => 'manual-history'] + $attrs);
    $empty = BankConnection::factory()->create(['bank_id' => 'manual-empty'] + $attrs);
    $transaction = Transaction::factory()->create(['team_id' => $this->manualWorkspace->id, 'bank_connection_id' => $history->id]);
    Livewire::test(ListBankConnections::class)
        ->assertActionHidden(TestAction::make('delete')->table($history))
        ->assertActionVisible(TestAction::make('delete')->table($empty))
        ->callAction(TestAction::make('delete')->table($empty))->assertHasNoActionErrors();

    expect($empty->fresh())->toBeNull()->and($history->fresh())->not->toBeNull()
        ->and((int) $transaction->fresh()->bank_connection_id)->toBe((int) $history->id);
    Http::assertNothingSent();
});

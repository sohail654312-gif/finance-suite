<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankConnections\Pages\ListBankConnections;
use App\Models\BankConnection;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('keeps pending and errored synthetic bank connections distinct without requesting data from the bank', function (string $state, string $icon, string $color): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $linked = BankConnection::factory()->create([
        'team_id' => $team->getKey(), 'bank_id' => 'synthetic-manual-bank', 'institution_name' => 'Synthetic draft bank',
        'status' => $state, 'plaid_access_token' => null, 'plaid_item_id' => null,
    ]);
    $before = $linked->fresh()->getRawOriginal();

    $list = Livewire::test(ListBankConnections::class)->assertCanSeeTableRecords([$linked])->assertSee('Synthetic draft bank');
    $status = $list->instance()->getTable()->getColumn('status');
    expect($status->getIcon($state, $linked))->toBe($icon)
        ->and($status->getColor($state, $linked))->toBe($color)
        ->and($linked->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
})->with([
    ['pending', 'heroicon-o-clock', 'warning'],
    ['error', 'heroicon-o-exclamation-circle', 'danger'],
]);

<?php

declare(strict_types=1);

use App\Filament\App\Resources\InventoryItems\InventoryItemResource;
use App\Filament\App\Resources\InventoryItems\Pages\CreateInventoryItem;
use App\Filament\App\Resources\InventoryItems\Pages\EditInventoryItem;
use App\Filament\App\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Models\InventoryItem;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('keeps the native catalogue read-only for a viewer and refuses mismatched workspaces for an accountant', function (): void {
    $teams = app(TeamManagementService::class);
    $owner = User::factory()->create();
    $team = $teams->createPersonalTeamForUser($owner);
    $other = $teams->createPersonalTeamForUser(User::factory()->create());
    $item = InventoryItem::factory()->create(['team_id' => $team->id]);
    $foreign = InventoryItem::factory()->create(['team_id' => $other->id]);
    $viewer = User::factory()->create(['current_team_id' => $team->id]);
    DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $this->actingAs($viewer);

    Livewire::test(ListInventoryItems::class)->assertCanSeeTableRecords([$item])->assertCanNotSeeTableRecords([$foreign])
        ->assertTableActionHidden('edit', $item)->assertTableActionHidden('delete', $item);
    Livewire::test(CreateInventoryItem::class)->assertForbidden();
    Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])->assertForbidden();

    DB::table('team_user')->where('user_id', $viewer->id)->where('team_id', $team->id)->update(['role' => 'accountant']);
    expect(InventoryItemResource::canCreate())->toBeTrue()->and(InventoryItemResource::canEdit($item))->toBeTrue()
        ->and(InventoryItemResource::canDelete($item))->toBeTrue()->and(InventoryItemResource::canDeleteAny())->toBeFalse()
        ->and(InventoryItemResource::canEdit($foreign))->toBeFalse()->and(InventoryItemResource::canDelete($foreign))->toBeFalse();
    Filament::setTenant($other, isQuiet: true);
    expect(InventoryItemResource::canCreate())->toBeFalse()->and(InventoryItemResource::canEdit($item))->toBeFalse()
        ->and(InventoryItemResource::canDelete($item))->toBeFalse()->and(InventoryItem::count())->toBe(2);
});

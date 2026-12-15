<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\InventoryItems\Pages;

use App\Filament\App\Resources\InventoryItems\InventoryItemResource;
use App\Models\InventoryItem;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;

class CreateInventoryItem extends CreateRecord
{
    #[\Override]
    protected static string $resource = InventoryItemResource::class;

    #[\Override]
    protected function handleRecordCreation(array $data): InventoryItem
    {
        $teamId = PersistedTeamAccess::selectedTeamId(write: true);
        abort_unless($teamId !== null && InventoryItemResource::canCreate(), 403);

        $item = new InventoryItem($data);
        $item->team()->associate($teamId);
        $item->save();

        return $item;
    }
}

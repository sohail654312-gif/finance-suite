<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\InventoryItems\Pages;

use App\Filament\App\Resources\InventoryItems\InventoryItemResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditInventoryItem extends EditRecord
{
    #[\Override]
    protected static string $resource = InventoryItemResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (Model $record): bool => InventoryItemResource::canDelete($record))
                ->authorize(fn (Model $record): bool => InventoryItemResource::canDelete($record)),
        ];
    }
}

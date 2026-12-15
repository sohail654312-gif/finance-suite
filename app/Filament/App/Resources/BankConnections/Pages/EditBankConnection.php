<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankConnections\Pages;

use App\Filament\App\Resources\BankConnections\BankConnectionResource;
use App\Models\BankConnection;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditBankConnection extends EditRecord
{
    #[\Override]
    protected static string $resource = BankConnectionResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()
                ->visible(fn (BankConnection $record): bool => BankConnectionResource::canDelete($record))
                ->using(fn (BankConnection $record): ?bool => BankConnectionResource::deleteManual($record)),
        ];
    }
}

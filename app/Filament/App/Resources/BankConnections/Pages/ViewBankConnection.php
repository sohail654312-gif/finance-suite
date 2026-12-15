<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankConnections\Pages;

use App\Filament\App\Resources\BankConnections\BankConnectionResource;
use App\Models\BankConnection;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/**
 * @property-read BankConnection $record
 */
class ViewBankConnection extends ViewRecord
{
    #[\Override]
    protected static string $resource = BankConnectionResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),

            Action::make('sync_transactions')
                ->label('Sync Transactions')
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->visible(fn (): bool => BankConnectionResource::canSyncPlaid($this->record))
                ->requiresConfirmation()
                ->action(fn () => BankConnectionResource::syncPlaid($this->record)),
        ];
    }
}

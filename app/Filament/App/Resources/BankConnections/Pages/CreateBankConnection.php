<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankConnections\Pages;

use App\Filament\App\Resources\BankConnections\BankConnectionResource;
use App\Support\PersistedTeamAccess;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateBankConnection extends CreateRecord
{
    #[\Override]
    protected static string $resource = BankConnectionResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['user_id'] = auth()->id();
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        abort_unless((int) Filament::getTenant()?->getKey() === $teamId, 403);
        $data['team_id'] = $teamId;

        return $data;
    }
}

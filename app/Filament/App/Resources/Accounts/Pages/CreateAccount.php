<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Accounts\Pages;

use App\Filament\App\Resources\Accounts\AccountResource;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;

class CreateAccount extends CreateRecord
{
    #[\Override]
    protected static string $resource = AccountResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['team_id'] = PersistedTeamAccess::requireWritableTeamId();
        $data['user_id'] = auth()->id();
        $data['balance'] = '0.00';
        $data['opening_balance'] = '0.00';

        return $data;
    }
}

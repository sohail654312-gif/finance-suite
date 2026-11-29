<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Customers\Pages;

use App\Filament\App\Resources\Customers\CustomerResource;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomer extends CreateRecord
{
    #[\Override]
    protected static string $resource = CustomerResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['team_id'] = PersistedTeamAccess::requireWritableTeamId();

        return $data;
    }
}

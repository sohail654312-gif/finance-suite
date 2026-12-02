<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Bills\Pages;

use App\Filament\App\Resources\Bills\BillResource;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;

class CreateBill extends CreateRecord
{
    #[\Override]
    protected static string $resource = BillResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['team_id'] = PersistedTeamAccess::requireWritableTeamId();

        return $data;
    }
}

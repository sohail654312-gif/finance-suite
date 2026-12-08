<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Payments\Pages;

use App\Filament\App\Resources\Payments\PaymentResource;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;

class CreatePayment extends CreateRecord
{
    #[\Override]
    protected static string $resource = PaymentResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        abort_if($teamId === null, 403);
        $data['team_id'] = $teamId;

        return $data;
    }
}

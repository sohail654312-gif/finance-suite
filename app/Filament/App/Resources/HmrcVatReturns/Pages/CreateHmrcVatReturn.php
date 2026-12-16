<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\HmrcVatReturns\Pages;

use App\Filament\App\Resources\HmrcVatReturns\HmrcVatReturnResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateHmrcVatReturn extends CreateRecord
{
    #[\Override]
    protected static string $resource = HmrcVatReturnResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Ensure company_id is set
        $companyId = auth()->user()->currentTeam->company_id ?? null;

        if (! $companyId) {
            throw ValidationException::withMessages(['data.period_key' => 'No company is associated with the selected workspace.']);
        }

        $data['company_id'] = $companyId;

        return $data;
    }
}

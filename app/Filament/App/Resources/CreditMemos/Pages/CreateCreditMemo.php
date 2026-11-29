<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditMemos\Pages;

use App\Filament\App\Resources\CreditMemos\CreditMemoResource;
use App\Models\Customer;
use App\Models\Invoice;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateCreditMemo extends CreateRecord
{
    #[\Override]
    protected static string $resource = CreditMemoResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['team_id'] = PersistedTeamAccess::requireWritableTeamId();
        if (! Customer::query()->whereKey($data['customer_id'])->where('team_id', $data['team_id'])->exists()) {
            throw ValidationException::withMessages(['data.customer_id' => 'Select a customer from this team.']);
        }
        if (! empty($data['invoice_id']) && ! Invoice::query()->whereKey($data['invoice_id'])
            ->where('team_id', $data['team_id'])->where('customer_id', $data['customer_id'])->exists()) {
            throw ValidationException::withMessages(['data.invoice_id' => 'Select an invoice for this customer and team.']);
        }

        return $data;
    }
}

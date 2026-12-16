<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DelayedCharges\Pages;

use App\Filament\App\Resources\DelayedCharges\DelayedChargeResource;
use App\Models\Account;
use App\Models\Customer;
use App\Models\DelayedCharge;
use App\Support\PersistedTeamAccess;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateDelayedCharge extends CreateRecord
{
    #[\Override]
    protected static string $resource = DelayedChargeResource::class;

    #[\Override]
    protected function handleRecordCreation(array $data): Model
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        abort_unless((int) Filament::getTenant()?->getKey() === $teamId, 403);
        abort_unless(Customer::whereKey($data['customer_id'])->where('team_id', $teamId)->exists()
            && (empty($data['account_id']) || Account::whereKey($data['account_id'])->where('team_id', $teamId)->exists()), 403);
        $charge = (new DelayedCharge($data))->forceFill(['team_id' => $teamId, 'status' => 'pending', 'invoice_id' => null]);
        if (! $charge->save()) {
            throw ValidationException::withMessages(['data.description' => 'The delayed charge could not be saved.']);
        }

        return $charge;
    }
}

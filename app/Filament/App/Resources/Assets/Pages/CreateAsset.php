<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Assets\Pages;

use App\Filament\App\Resources\Assets\AssetResource;
use App\Models\Asset;
use App\Support\PersistedTeamAccess;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateAsset extends CreateRecord
{
    #[\Override]
    protected static string $resource = AssetResource::class;

    #[\Override]
    protected function handleRecordCreation(array $data): Model
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        abort_unless((int) Filament::getTenant()?->getKey() === $teamId, 403);
        $asset = (new Asset($data))->forceFill(['team_id' => $teamId]);
        if (! $asset->save()) {
            throw ValidationException::withMessages(['data.asset_name' => 'The asset could not be saved.']);
        }

        return $asset;
    }
}

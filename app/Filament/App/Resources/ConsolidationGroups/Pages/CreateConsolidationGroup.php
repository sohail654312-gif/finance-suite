<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ConsolidationGroups\Pages;

use App\Filament\App\Resources\ConsolidationGroups\ConsolidationGroupResource;
use App\Models\ConsolidationGroup;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;

/**
 * @property-read ConsolidationGroup $record
 */
class CreateConsolidationGroup extends CreateRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    #[\Override]
    protected static string $resource = ConsolidationGroupResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // The current tenant team owns the group.
        $data['owner_team_id'] = PersistedTeamAccess::requireWritableTeamId();

        return $data;
    }

    protected function afterCreate(): void
    {
        ConsolidationGroupResource::enforceAllowedMembers($this->record);
    }
}

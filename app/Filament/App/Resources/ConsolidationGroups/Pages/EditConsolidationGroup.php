<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ConsolidationGroups\Pages;

use App\Filament\App\Resources\ConsolidationGroups\ConsolidationGroupResource;
use App\Models\ConsolidationGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

/**
 * @property-read ConsolidationGroup $record
 */
class EditConsolidationGroup extends EditRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    #[\Override]
    protected static string $resource = ConsolidationGroupResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        ConsolidationGroupResource::enforceAllowedMembers($this->record);
    }

    protected function beforeValidate(): void
    {
        abort_unless(ConsolidationGroupResource::canEdit($this->getRecord()), 403);
        $current = ConsolidationGroup::query()->whereKey($this->getRecord()->getKey())->lockForUpdate()->firstOrFail();
        abort_unless(ConsolidationGroupResource::canEdit($current), 403);
    }
}

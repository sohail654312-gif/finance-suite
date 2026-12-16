<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankStatements\Pages;

use App\Filament\App\Resources\BankStatements\BankStatementResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBankStatement extends CreateRecord
{
    #[\Override]
    protected static string $resource = BankStatementResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $teamId = BankStatementResource::workspaceId(write: true);
        abort_if($teamId === null, 403);
        $data['team_id'] = $teamId;

        return $data;
    }
}

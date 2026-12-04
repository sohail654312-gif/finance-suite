<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ApprovalRules\Pages;

use App\Filament\App\Resources\ApprovalRules\ApprovalRuleResource;
use Filament\Resources\Pages\CreateRecord;

class CreateApprovalRule extends CreateRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    #[\Override]
    protected static string $resource = ApprovalRuleResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $teamId = ApprovalRuleResource::managedTeamId();
        abort_if($teamId === null, 403);
        $data['team_id'] = $teamId;

        return $data;
    }
}

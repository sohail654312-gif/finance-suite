<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ApprovalRules\Pages;

use App\Filament\App\Resources\ApprovalRules\ApprovalRuleResource;
use App\Models\ApprovalRule;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditApprovalRule extends EditRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    #[\Override]
    protected static string $resource = ApprovalRuleResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function beforeValidate(): void
    {
        $current = ApprovalRule::query()->whereKey($this->getRecord()->getKey())->lockForUpdate()->firstOrFail();
        abort_unless(ApprovalRuleResource::canEdit($current), 403);
    }
}

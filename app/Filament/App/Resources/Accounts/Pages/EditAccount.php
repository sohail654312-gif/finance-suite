<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Accounts\Pages;

use App\Filament\App\Resources\Accounts\AccountResource;
use App\Support\PersistedTeamAccess;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditAccount extends EditRecord
{
    #[\Override]
    protected static string $resource = AccountResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        abort_unless(PersistedTeamAccess::canWriteRecord($this->getRecord()), 403);
        try {
            $this->getRecord()->getConnection()->transaction(fn () => parent::save($shouldRedirect, $shouldSendSavedNotification));
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['data.account_number' => $exception->getMessage()]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Bills\Pages;

use App\Filament\App\Resources\Bills\BillResource;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditBill extends EditRecord
{
    #[\Override]
    protected static string $resource = BillResource::class;

    #[\Override]
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        abort_unless(PersistedTeamAccess::canWriteRecord($this->getRecord()), 403);
        try {
            $this->getRecord()->getConnection()->transaction(function () use ($shouldRedirect, $shouldSendSavedNotification): void {
                parent::save($shouldRedirect, $shouldSendSavedNotification);
            });
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['data.items' => $exception->getMessage()]);
        }
    }
}

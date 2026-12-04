<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\JournalEntries\Pages;

use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use App\Models\JournalEntry;
use App\Rules\DoubleEntryValidator;
use App\Support\PersistedTeamAccess;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property-read JournalEntry $record
 */
class EditJournalEntry extends EditRecord
{
    #[\Override]
    protected static string $resource = JournalEntryResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->visible(fn (): bool => ! $this->record->is_posted),
        ];
    }

    protected function beforeValidate(): void
    {
        // Don't allow editing posted entries
        if ($this->record->is_posted) {
            throw ValidationException::withMessages(['data.lines' => 'Posted journal entries must be reversed instead of edited.']);
        }

        $lines = $this->data['lines'] ?? [];

        $validator = new DoubleEntryValidator($lines);

        if (! $validator->passes('lines', $lines)) {
            throw ValidationException::withMessages(['data.lines' => $validator->message()]);
        }
    }

    #[\Override]
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        abort_unless(PersistedTeamAccess::canWriteRecord($this->getRecord()), 403);
        try {
            $this->getRecord()->getConnection()->transaction(fn () => parent::save($shouldRedirect, $shouldSendSavedNotification));
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['data.lines' => $exception->getMessage()]);
        }
    }
}

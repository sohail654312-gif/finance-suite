<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\JournalEntries\Pages;

use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use App\Rules\DoubleEntryValidator;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateJournalEntry extends CreateRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    #[\Override]
    protected static string $resource = JournalEntryResource::class;

    #[\Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['user_id'] = Auth::id();
        $data['team_id'] = PersistedTeamAccess::requireWritableTeamId();

        return $data;
    }

    protected function beforeValidate(): void
    {
        $lines = $this->data['lines'] ?? [];

        $validator = new DoubleEntryValidator($lines);

        if (! $validator->passes('lines', $lines)) {
            throw ValidationException::withMessages(['data.lines' => $validator->message()]);
        }
    }

    public function create(bool $another = false): void
    {
        try {
            parent::create($another);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['data.lines' => $exception->getMessage()]);
        }
    }

    #[\Override]
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}

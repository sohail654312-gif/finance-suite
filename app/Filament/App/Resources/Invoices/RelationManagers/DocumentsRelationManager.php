<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Invoices\RelationManagers;

use App\Models\Bill;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Services\DocumentService;
use App\Support\PersistedTeamAccess;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    #[\Override]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::belongsToSelectedWorkspace($ownerRecord) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    private static function belongsToSelectedWorkspace(Model $owner, bool $write = false): bool
    {
        $routedTenant = Filament::getTenant();
        $selected = PersistedTeamAccess::selectedTeamId(write: $write);

        return ($owner instanceof Invoice || $owner instanceof Bill)
            && $selected === (int) $owner->team_id
            && ($routedTenant === null || (int) $routedTenant->getKey() === $selected);
    }

    #[\Override]
    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn ($query) => $query->where('documents.team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('currentVersion.version_number')
                    ->label('Version'),
                TextColumn::make('retention_until')
                    ->date(),
            ])
            ->headerActions([
                Action::make('attach')
                    ->label('Attach')
                    ->authorize(fn (): bool => self::belongsToSelectedWorkspace($this->getOwnerRecord(), write: true))
                    ->form([
                        FileUpload::make('file')
                            ->storeFiles(false)
                            ->required(),
                        DatePicker::make('retention_until'),
                    ])
                    ->action(function (array $data): void {
                        /** @var UploadedFile $file */
                        $file = $data['file'];
                        /** @var string|null $retentionUntil */
                        $retentionUntil = $data['retention_until'] ?? null;

                        $owner = $this->getOwnerRecord();
                        abort_unless(($owner instanceof Invoice || $owner instanceof Bill)
                            && self::belongsToSelectedWorkspace($owner, write: true), 403);

                        app(DocumentService::class)->attach(
                            $owner,
                            $file,
                            filled($retentionUntil) ? Carbon::parse($retentionUntil) : null,
                        );
                    }),
            ])
            ->recordActions([
                Action::make('uploadVersion')
                    ->label('Upload new version')
                    ->authorize(fn (): bool => self::belongsToSelectedWorkspace($this->getOwnerRecord(), write: true))
                    ->form([
                        FileUpload::make('file')
                            ->storeFiles(false)
                            ->required(),
                    ])
                    ->action(function (Document $record, array $data): void {
                        $this->authorizeDocument($record, write: true);
                        /** @var UploadedFile $file */
                        $file = $data['file'];

                        app(DocumentService::class)->addVersion($record, $file);
                    }),
                Action::make('download')
                    ->label('Download')
                    ->action(function (Document $record) {
                        $this->authorizeDocument($record);
                        /** @var DocumentVersion|null $version */
                        $version = $record->currentVersion;

                        $disk = Storage::disk($record->disk);
                        abort_if($version === null || ! $disk->exists($version->path), 404);

                        return $disk->download($version->path, $record->name);
                    }),
            ]);
    }

    private function authorizeDocument(Document $document, bool $write = false): void
    {
        $owner = $this->getOwnerRecord();
        abort_unless(($owner instanceof Invoice || $owner instanceof Bill) && self::belongsToSelectedWorkspace($owner, write: $write)
            && (string) $document->team_id === (string) $owner->team_id
            && $owner->documents()->whereKey($document->getKey())->exists(), 403);
    }
}

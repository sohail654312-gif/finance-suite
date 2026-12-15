<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankConnections;

use App\Filament\App\Resources\BankConnections\Pages\CreateBankConnection;
use App\Filament\App\Resources\BankConnections\Pages\EditBankConnection;
use App\Filament\App\Resources\BankConnections\Pages\ListBankConnections;
use App\Filament\App\Resources\BankConnections\Pages\ViewBankConnection;
use App\Jobs\SyncPlaidTransactionsJob;
use App\Models\BankConnection;
use App\Services\PlaidService;
use App\Support\PersistedTeamAccess;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BankConnectionResource extends Resource
{
    #[\Override]
    protected static ?string $model = BankConnection::class;

    protected static bool $isScopedToTenant = false;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Banking';

    #[\Override]
    protected static ?int $navigationSort = 1;

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        $visibleId = $teamId !== null && (int) Filament::getTenant()?->getKey() === $teamId ? $teamId : -1;

        return parent::getEloquentQuery()->where('team_id', $visibleId);
    }

    #[\Override]
    public static function canCreate(): bool
    {
        $teamId = PersistedTeamAccess::selectedTeamId(write: true);

        return $teamId !== null && (int) Filament::getTenant()?->getKey() === $teamId && parent::canCreate();
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return $record instanceof BankConnection && self::canManageManual($record) && parent::canEdit($record);
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return $record instanceof BankConnection && self::canManageManual($record)
            && ! $record->transactions()->exists() && ! $record->bankFeedTransactions()->exists()
            && ! $record->balances()->exists() && parent::canDelete($record);
    }

    public static function deleteManual(BankConnection $record): ?bool
    {
        return $record->getConnection()->transaction(function () use ($record): ?bool {
            $stored = self::getEloquentQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($stored instanceof BankConnection && self::canDelete($stored), 403);

            return $stored->delete();
        });
    }

    private static function canManageManual(BankConnection $record): bool
    {
        return (int) Filament::getTenant()?->getKey() === (int) $record->team_id
            && PersistedTeamAccess::canWriteRecord($record)
            && ! in_array($record->bank_id, ['wise', 'revolut', 'plaid'], true)
            && blank($record->plaid_item_id)
            && blank($record->getRawOriginal('wise_access_token'))
            && blank($record->getRawOriginal('revolut_access_token'))
            && blank($record->getRawOriginal('plaid_access_token'));
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Connection Details')
                    ->schema([
                        TextInput::make('institution_name')
                            ->label('Bank/Institution Name')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('bank_id')
                            ->label('Bank ID')
                            ->required()
                            ->rule('not_in:plaid,wise,revolut')
                            ->maxLength(255)
                            ->helperText('Internal identifier for this bank connection'),

                        Select::make('status')
                            ->label('Connection Status')
                            ->options([
                                'active' => 'Active',
                                'inactive' => 'Inactive',
                                'error' => 'Error',
                                'pending' => 'Pending',
                            ])
                            ->required()
                            ->default('pending'),
                    ])->columns(2),

                Section::make('Plaid Integration')
                    ->schema([
                        TextInput::make('plaid_item_id')
                            ->label('Plaid Item ID')
                            ->maxLength(255)
                            ->disabled()
                            ->helperText('Automatically populated when connected via Plaid'),

                        TextInput::make('plaid_institution_id')
                            ->label('Plaid Institution ID')
                            ->maxLength(255)
                            ->disabled()
                            ->helperText('Plaid institution identifier'),

                        DateTimePicker::make('last_synced_at')
                            ->label('Last Synced')
                            ->disabled()
                            ->helperText('Last time transactions were synced from Plaid'),
                    ])->columns(2)
                    ->collapsible()
                    ->collapsed(fn ($record): bool => ! $record || ! $record->plaid_item_id),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('institution_name')
                    ->label('Institution')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('bank_id')
                    ->label('Bank ID')
                    ->searchable()
                    ->toggleable(),

                IconColumn::make('status')
                    ->label('Status')
                    ->icon(fn (string $state): string => match ($state) {
                        'active' => 'heroicon-o-check-circle',
                        'inactive' => 'heroicon-o-x-circle',
                        'error' => 'heroicon-o-exclamation-circle',
                        'pending' => 'heroicon-o-clock',
                        'requires_reauth' => 'heroicon-o-key',
                        default => 'heroicon-o-question-mark-circle',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'inactive' => 'gray',
                        'error' => 'danger',
                        'pending', 'requires_reauth' => 'warning',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('plaid_item_id')
                    ->label('Plaid Connected')
                    ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')
                    ->badge()
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->sortable(),

                TextColumn::make('last_synced_at')
                    ->label('Last Synced')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('Never'),

                TextColumn::make('transactions_count')
                    ->label('Transactions')
                    ->counts('transactions')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                        'error' => 'Error',
                        'pending' => 'Pending',
                    ]),

                Tables\Filters\TernaryFilter::make('plaid_connected')
                    ->label('Plaid Connected')
                    ->queries(
                        true: fn ($query) => $query->whereNotNull('plaid_item_id'),
                        false: fn ($query) => $query->whereNull('plaid_item_id'),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),

                Action::make('sync_transactions')
                    ->label('Sync Transactions')
                    ->icon('heroicon-o-arrow-path')
                    ->color('primary')
                    ->visible(fn (BankConnection $record): bool => self::canSyncPlaid($record))
                    ->requiresConfirmation()
                    ->action(fn (BankConnection $record) => self::syncPlaid($record)),

                Action::make('disconnect')
                    ->label('Disconnect')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (BankConnection $record): bool => self::canManagePlaid($record))
                    ->requiresConfirmation()
                    ->modalHeading('Disconnect Bank Connection')
                    ->modalDescription('Are you sure you want to disconnect this bank? This will remove the Plaid connection but keep historical transaction data.')
                    ->action(function (BankConnection $record): void {
                        abort_unless(self::canManagePlaid($record), 403);

                        try {
                            $plaidService = app(PlaidService::class);
                            if (! $plaidService->removeItem($record->plaid_access_token)) {
                                throw new Exception('Provider removal was not confirmed.');
                            }

                            $record->update([
                                'status' => 'inactive',
                                'plaid_access_token' => null,
                                'plaid_item_id' => null,
                                'plaid_institution_id' => null,
                                'plaid_cursor' => null,
                            ]);

                            Notification::make()
                                ->title('Bank Disconnected')
                                ->body('The bank connection has been removed.')
                                ->success()
                                ->send();
                        } catch (Exception $e) {
                            Notification::make()
                                ->title('Disconnect Failed')
                                ->body('Could not disconnect this bank connection. Please retry or contact support.')
                                ->danger()
                                ->send();
                        }
                    }),

                DeleteAction::make()
                    ->visible(fn (BankConnection $record): bool => self::canDelete($record))
                    ->using(fn (BankConnection $record): ?bool => self::deleteManual($record)),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('New Connection'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function canSyncPlaid(BankConnection $record): bool
    {
        return $record->status === 'active' && self::canManagePlaid($record);
    }

    private static function canManagePlaid(BankConnection $record): bool
    {
        $hasPlaidProvider = $record->bank_id === 'plaid'
            || ($record->plaid_institution_id !== null && $record->bank_id === $record->plaid_institution_id
                && ! in_array($record->bank_id, ['wise', 'revolut'], true));

        return $hasPlaidProvider && filled($record->plaid_item_id)
            && (int) Filament::getTenant()?->getKey() === (int) $record->team_id
            && PersistedTeamAccess::canWriteRecord($record) && filled($record->getRawOriginal('plaid_access_token'));
    }

    public static function syncPlaid(BankConnection $record): void
    {
        abort_unless(self::canSyncPlaid($record), 403);

        try {
            $job = new SyncPlaidTransactionsJob((int) $record->getKey());
            $job->handle(app(PlaidService::class));
            ['added' => $added, 'modified' => $modified, 'removed' => $removed] = $job->summary;

            Notification::make()
                ->title('Transactions Synced Successfully')
                ->body("Added: {$added}, Modified: {$modified}, Removed: {$removed}")
                ->success()
                ->send();
        } catch (\Throwable) {
            Notification::make()
                ->title('Sync Failed')
                ->body('Transactions could not be synchronized. Review the connection and retry.')
                ->danger()
                ->send();
        }
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            // We can add relation managers here later
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListBankConnections::route('/'),
            'create' => CreateBankConnection::route('/create'),
            'view' => ViewBankConnection::route('/{record}'),
            'edit' => EditBankConnection::route('/{record}/edit'),
        ];
    }
}

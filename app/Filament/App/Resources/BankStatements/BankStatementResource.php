<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankStatements;

use App\Filament\App\Resources\BankStatements\Pages\CreateBankStatement;
use App\Filament\App\Resources\BankStatements\Pages\EditBankStatement;
use App\Filament\App\Resources\BankStatements\Pages\ListBankStatements;
use App\Models\Account;
use App\Models\BankStatement;
use App\Modules\Reconciliation\ReconciliationModule;
use App\Notifications\ImportFailedNotification;
use App\Services\BankLedgerReconciliation;
use App\Services\BankStatementImportService;
use App\Services\ReconciliationService;
use App\Support\PersistedTeamAccess;
use DomainException;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class BankStatementResource extends Resource
{
    #[\Override]
    protected static ?string $model = BankStatement::class;

    protected static bool $isScopedToTenant = false;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Banking';

    #[\Override]
    protected static ?int $navigationSort = 2;

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('bank_statements.team_id', self::workspaceId() ?? -1)
            ->with('account.currency');
    }

    public static function workspaceId(bool $write = false): ?int
    {
        // The app panel has no route tenant. Always verify the persisted selection;
        // a routed admin tenant must agree with it instead of overriding it.
        $selected = PersistedTeamAccess::selectedTeamId(write: $write);
        $routedTenant = Filament::getTenant();

        return $routedTenant === null || (int) $routedTenant->getKey() === $selected ? $selected : null;
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return self::workspaceId(write: true) !== null && parent::canCreate();
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return $record instanceof BankStatement && self::canWriteStatement($record) && parent::canEdit($record);
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return $record instanceof BankStatement && self::canWriteStatement($record) && parent::canDelete($record);
    }

    #[\Override]
    public static function canDeleteAny(): bool
    {
        return self::workspaceId(write: true) !== null && parent::canDeleteAny();
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Statement Information')
                    ->schema([
                        DatePicker::make('statement_date')
                            ->label('Statement Date')
                            ->required()
                            ->helperText('The date of the bank statement'),

                        Select::make('account_id')
                            ->relationship('account', 'account_name', modifyQueryUsing: fn (Builder $query): Builder => $query->where('accounts.team_id', self::workspaceId() ?? -1))
                            ->rule(fn () => Rule::exists(Account::class, 'id')->where('team_id', self::workspaceId() ?? -1))
                            ->label('Bank Account')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->helperText('Select the bank account for this statement'),
                    ])->columns(2),

                Section::make('Statement Balances')
                    ->schema([
                        TextInput::make('total_credits')
                            ->label('Total Credits')
                            ->required()
                            ->numeric()
                            ->step(0.01)
                            ->helperText('Total credits on the statement'),

                        TextInput::make('total_debits')
                            ->label('Total Debits')
                            ->required()
                            ->numeric()
                            ->step(0.01)
                            ->helperText('Total debits on the statement'),

                        TextInput::make('ending_balance')
                            ->label('Ending Balance')
                            ->required()
                            ->numeric()
                            ->step(0.01)
                            ->helperText('Ending balance on the statement'),
                    ])->columns(3),

            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('statement_date')
                    ->label('Statement Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('account.account_name')
                    ->label('Bank Account')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('total_credits')
                    ->label('Credits')
                    ->formatStateUsing(fn (string $state, BankStatement $record): string => self::statementAmountLabel($state, $record))
                    ->sortable(),

                TextColumn::make('total_debits')
                    ->label('Debits')
                    ->formatStateUsing(fn (string $state, BankStatement $record): string => self::statementAmountLabel($state, $record))
                    ->sortable(),

                TextColumn::make('ending_balance')
                    ->label('Ending Balance')
                    ->formatStateUsing(fn (string $state, BankStatement $record): string => self::statementAmountLabel($state, $record))
                    ->sortable(),

                IconColumn::make('reconciled')
                    ->label('Reconciled')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle')
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->sortable(),

                TextColumn::make('transactions_count')
                    ->label('Transactions')
                    ->counts('transactions')
                    ->sortable()
                    ->badge()
                    ->color('info'),
            ])
            ->filters([
                Filter::make('date')
                    ->label('Date Range')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From'),
                        DatePicker::make('until')
                            ->label('Until'),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when(
                            $data['from'],
                            fn ($query) => $query->whereDate('statement_date', '>=', $data['from'])
                        )
                        ->when(
                            $data['until'],
                            fn ($query) => $query->whereDate('statement_date', '<=', $data['until'])
                        )),

                Tables\Filters\TernaryFilter::make('reconciled')
                    ->label('Reconciliation Status')
                    ->placeholder('All statements')
                    ->trueLabel('Reconciled')
                    ->falseLabel('Not reconciled'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),

                Action::make('import')
                    ->label('Import Transactions')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('primary')
                    ->authorize(fn (BankStatement $record): bool => self::canWriteStatement($record))
                    ->form([
                        FileUpload::make('statement_file')
                            ->model([]) // Scope file provenance to the transient upload.
                            ->label('Statement File')
                            ->disk('local')
                            ->directory('statement-imports')
                            ->preventFilePathTampering()
                            ->acceptedFileTypes(['text/csv', 'application/x-ofx'])
                            ->getUploadedFileNameForStorageUsing(
                                fn (TemporaryUploadedFile $file): string => $file->getMimeType() === 'application/x-ofx'
                                    ? Str::ulid().'.ofx'
                                    : $file->hashName()
                            )
                            ->maxSize(5120)
                            ->required()
                            ->helperText('Upload a CSV or OFX file'),
                    ])
                    ->action(function (BankStatement $record, array $data): void {
                        abort_unless(self::canWriteStatement($record), 403);
                        $importService = app(BankStatementImportService::class);

                        if (isset($data['statement_file'])) {
                            $path = Storage::disk('local')->path($data['statement_file']);
                            try {
                                if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'csv') {
                                    $summary = $importService->importCsvWithSummary($path, $record);
                                    $body = "Imported {$summary['transactions']->count()}; already imported {$summary['duplicates']}.";

                                    if ($summary['rejected'] > 0) {
                                        $records = implode(', ', $summary['rejected_records']);
                                        $warning = Notification::make()->title('CSV import needs review')
                                            ->body($body." Rejected {$summary['rejected']}. Check CSV record numbers {$records} before reconciliation.")
                                            ->warning();
                                        $warning->send();
                                        if ($operator = auth()->user()) {
                                            $warning->sendToDatabase($operator);
                                        }

                                        return;
                                    }

                                    Notification::make()->title('Import Complete')->body($body)->success()->send();

                                    return;
                                }

                                $transactions = $importService->importUploadedStatement($path, $record);

                                Notification::make()
                                    ->title('Import Complete')
                                    ->body("Successfully imported {$transactions->count()} transactions")
                                    ->success()
                                    ->send();
                            } catch (Exception $e) {
                                Notification::make()
                                    ->title('Import Failed')
                                    ->body($e->getMessage())
                                    ->danger()
                                    ->send();

                                auth()->user()?->notify(new ImportFailedNotification($record, $e->getMessage()));
                            } finally {
                                Storage::disk('local')->delete($data['statement_file']);
                            }
                        }
                    }),

                Action::make('reconcile')
                    ->label('Reconcile')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize(fn (BankStatement $record): bool => self::canWriteStatement($record))
                    ->visible(fn (BankStatement $record): bool => ReconciliationModule::isActive() && $record->transactions()->exists() && ! $record->reconciled)
                    ->requiresConfirmation()
                    ->modalHeading('Reconcile Bank Statement')
                    ->modalDescription('This will attempt to match and reconcile all transactions for this statement.')
                    ->action(function (BankStatement $record): void {
                        abort_unless(self::canWriteStatement($record), 403);
                        $reconciliationService = app(ReconciliationService::class);
                        $result = $reconciliationService->reconcileStatement($record);

                        $matched = (int) $result['matched_transactions'];
                        $unmatched = (int) $result['unmatched_transactions'];
                        $balanceDiscrepancy = abs((float) $result['balance_discrepancy']);

                        if ($result['reconciled']) {
                            Notification::make()
                                ->title('Reconciliation Complete')
                                ->body("All {$matched} transactions matched successfully!")
                                ->success()
                                ->send();
                        } else {
                            $message = "Matched: {$matched}, Unmatched: {$unmatched}";
                            if ($balanceDiscrepancy >= 0.01) {
                                $message .= ', Balance discrepancy: '.self::statementAmountLabel(number_format($balanceDiscrepancy, 2, '.', ''), $record);
                            }

                            Notification::make()
                                ->title('Reconciliation Completed with Issues')
                                ->body($message)
                                ->warning()
                                ->send();
                        }
                    }),

                Action::make('reviewPostedLedger')
                    ->label('Review posted ledger')
                    ->icon('heroicon-o-scale')
                    ->visible(fn (BankStatement $record): bool => self::canReviewPostedLedger($record))
                    ->authorize(fn (BankStatement $record): bool => self::canReviewPostedLedger($record))
                    ->modalHeading('Bank-to-ledger review')
                    ->modalWidth('4xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(function (BankStatement $record): View {
                        abort_unless(self::canReviewPostedLedger($record), 403);

                        try {
                            $result = app(BankLedgerReconciliation::class)->review($record->getKey());

                            return view('filament.finance.bank-posted-ledger-review', ['result' => $result, 'reason' => null]);
                        } catch (DomainException $exception) {
                            return view('filament.finance.bank-posted-ledger-review', ['result' => null, 'reason' => $exception->getMessage()]);
                        }
                    }),

                Action::make('view_discrepancies')
                    ->label('View Discrepancies')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('warning')
                    ->visible(fn (BankStatement $record) => ReconciliationModule::isActive() && $record->transactions()->exists())
                    ->modalHeading('Reconciliation Discrepancies')
                    ->modalContent(function (BankStatement $record): Factory|View {
                        $reconciliationService = app(ReconciliationService::class);
                        $result = $reconciliationService->preview($record);

                        return view('filament.modals.reconciliation-discrepancies', [
                            'result' => $result,
                            'statementCurrency' => self::statementCurrency($record),
                        ]);
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('statement_date', 'desc');
    }

    private static function statementCurrency(BankStatement $statement): ?string
    {
        $account = $statement->account;
        if (! $account instanceof Account || (int) $account->team_id !== (int) $statement->team_id) {
            return null;
        }
        $code = $account->currency?->code;

        return is_string($code) && preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : null;
    }

    private static function statementAmountLabel(string $amount, BankStatement $statement): string
    {
        $code = self::statementCurrency($statement);

        return $code === null ? $amount.' (currency unknown)' : $code.' '.$amount;
    }

    private static function canWriteStatement(BankStatement $statement): bool
    {
        return self::workspaceId(write: true) === (int) $statement->team_id;
    }

    private static function canReviewPostedLedger(BankStatement $statement): bool
    {
        return self::canWriteStatement($statement) && static::canView($statement);
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListBankStatements::route('/'),
            'create' => CreateBankStatement::route('/create'),
            'edit' => EditBankStatement::route('/{record}/edit'),
        ];
    }
}

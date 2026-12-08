<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Bills;

use App\Filament\App\Actions\SubmitGeneratedJournal;
use App\Filament\App\Resources\Bills\Pages\CreateBill;
use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Bills\Pages\ListBills;
use App\Filament\App\Resources\Bills\RelationManagers\PaymentsRelationManager;
use App\Filament\App\Resources\Invoices\RelationManagers\DocumentsRelationManager;
use App\Models\Bill;
use App\Models\TaxRate;
use App\Models\VendorCreditApplication;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Support\BillDisplayCurrency;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class BillResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('bills.team_id', PersistedTeamAccess::selectedTeamId() ?? -1);
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return PersistedTeamAccess::selectedTeamId(write: true) !== null && parent::canCreate();
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return PersistedTeamAccess::canWriteRecord($record) && parent::canEdit($record);
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return $record instanceof Bill && PersistedTeamAccess::canWriteRecord($record)
            && $record->journal_entry_id === null && ! $record->payments()->exists()
            && ! VendorCreditApplication::where('bill_id', $record->getKey())->exists() && parent::canDelete($record);
    }

    #[\Override]
    protected static ?string $model = Bill::class;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-refund';

    #[\Override]
    protected static ?int $navigationSort = 3;

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Vendors';

    #[\Override]
    protected static ?string $recordTitleAttribute = 'bill_number';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('vendor_id')
                    ->relationship('vendor', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
                    ->rules(['integer', Rule::exists('vendors', 'vendor_id')->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)])
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->required()
                    ->searchable()
                    ->preload(),

                TextInput::make('bill_number')
                    ->disabled()
                    ->dehydrated(false)
                    ->visible(fn ($record): bool => $record !== null),

                DatePicker::make('bill_date')
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->required()
                    ->default(now()),

                DatePicker::make('due_date')
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->required()
                    ->minDate(fn ($get) => $get('bill_date'))
                    ->default(now()->addDays(30)),

                Select::make('purchase_order_id')
                    ->relationship('purchaseOrder', 'po_number', modifyQueryUsing: fn (Builder $query): Builder => $query->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
                    ->rules(['nullable', 'integer', Rule::exists('purchase_orders', 'purchase_order_id')->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)])
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->searchable()
                    ->preload(),

                TextInput::make('reference_number')
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->label('Reference/PO #'),

                Select::make('tax_rate_id')
                    ->relationship('taxRate', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
                    ->rules(['nullable', 'integer', Rule::exists('tax_rates', 'tax_rate_id')->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)])
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->live()
                    ->afterStateUpdated(function ($state, callable $set, $get): void {
                        if ($state && $get('subtotal_amount')) {
                            $taxRate = TaxRate::find($state);
                            $taxAmount = $get('subtotal_amount') * ($taxRate->rate / 100);
                            $set('tax_amount', $taxAmount);
                        }
                    }),

                Repeater::make('items')
                    ->relationship()
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->schema([
                        Select::make('account_id')
                            ->relationship('account', 'account_name', modifyQueryUsing: fn (Builder $query): Builder => $query
                                ->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)->where('account_type', 'expense')->where('is_active', true))
                            ->required()
                            ->rules(['integer', Rule::exists('accounts', 'id')->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)
                                ->where('account_type', 'expense')->where('is_active', true)])
                            ->searchable()
                            ->preload(),
                        TextInput::make('description')
                            ->required()
                            ->columnSpan(2),
                        TextInput::make('quantity')
                            ->numeric()
                            ->default(1)
                            ->required()
                            ->live(),
                        TextInput::make('unit_price')
                            ->numeric()
                            ->required()
                            ->live(),
                    ])
                    ->columns(4)
                    ->defaultItems(1)
                    ->collapsible(),

                TextInput::make('subtotal_amount')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),

                TextInput::make('tax_amount')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),

                TextInput::make('total_amount')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),

                Select::make('status')
                    ->disabled(fn (?Bill $record): bool => $record?->journal_entry_id !== null)
                    ->options([
                        'draft' => 'Draft',
                        'open' => 'Open',
                        'paid' => 'Paid',
                        'overdue' => 'Overdue',
                        'void' => 'Void',
                    ])
                    ->default('draft')
                    ->required(),

                Textarea::make('notes')
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['team', 'journalEntry.lines.account.currency']))
            ->columns([
                TextColumn::make('bill_number')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('vendor.name')
                    ->label('Vendor')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('bill_date')
                    ->date()
                    ->sortable(),

                TextColumn::make('due_date')
                    ->date()
                    ->sortable(),

                TextColumn::make('total_amount')
                    ->formatStateUsing(fn (string $state, Bill $record): string => BillDisplayCurrency::label($state, BillDisplayCurrency::forBill($record)))
                    ->sortable(),

                TextColumn::make('amount_paid')
                    ->formatStateUsing(fn (string $state, Bill $record): string => BillDisplayCurrency::label($state, BillDisplayCurrency::forBill($record)))
                    ->sortable(),

                TextColumn::make('payment_status')
                    ->badge()
                    ->colors([
                        'danger' => 'unpaid',
                        'warning' => 'partial',
                        'success' => 'paid',
                    ]),

                TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'secondary' => 'draft',
                        'info' => 'open',
                        'success' => 'paid',
                        'danger' => 'overdue',
                        'warning' => 'void',
                    ]),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'draft' => 'Draft',
                        'open' => 'Open',
                        'paid' => 'Paid',
                        'overdue' => 'Overdue',
                        'void' => 'Void',
                    ]),
                SelectFilter::make('payment_status')
                    ->options([
                        'unpaid' => 'Unpaid',
                        'partial' => 'Partial',
                        'paid' => 'Paid',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('submitForApproval')->label('Submit for approval')->requiresConfirmation()
                    ->visible(fn (Bill $record): bool => $record->journal_entry_id === null && static::canEdit($record))
                    ->action(function (Bill $record): void {
                        try {
                            $record->submitForApproval();
                            Notification::make()->title('Approval submission processed')->success()->send();
                        } catch (\DomainException|\RuntimeException $exception) {
                            Notification::make()->title('Cannot submit bill')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                SubmitGeneratedJournal::make(),
                Action::make('postToLedger')->label('Post to ledger')->requiresConfirmation()
                    ->visible(fn (Bill $record): bool => $record->journal_entry_id === null && static::canEdit($record))
                    ->action(function (Bill $record): void {
                        try {
                            app(BillPostingService::class)->post($record);
                            Notification::make()->title('Bill posted to ledger')->success()->send();
                        } catch (\DomainException|\RuntimeException $exception) {
                            Notification::make()->title('Cannot post bill')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('recordPaymentAndPost')->label('Record and post payment')
                    ->modalDescription('Record a supplier payment that has already been made. Use Record payment for review when approval is required.')
                    ->visible(fn (Bill $record): bool => $record->journal_entry_id !== null && static::canEdit($record)
                        && bccomp($record->amount_due, '0.00', 2) > 0)
                    ->schema(self::paymentForm())
                    ->action(function (Bill $record, array $data): void {
                        try {
                            $record->getConnection()->transaction(function () use ($record, $data): void {
                                $source = Bill::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
                                abort_unless(PersistedTeamAccess::canWriteRecord($source), 403);
                                $payment = $source->recordPayment($data);
                                app(BillPaymentPostingService::class)->post($payment);
                            });
                            Notification::make()->title('Supplier payment recorded and posted')->success()->send();
                        } catch (\DomainException|\RuntimeException $exception) {
                            Notification::make()->title('Cannot record payment')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('recordPaymentForReview')->label('Record payment for review')
                    ->modalDescription('Record a supplier payment that has already been made and submit its details for posting review. This does not send money.')
                    ->visible(fn (Bill $record): bool => $record->journal_entry_id !== null && static::canEdit($record)
                        && bccomp($record->amount_due, '0.00', 2) > 0)
                    ->schema(self::paymentForm())
                    ->action(function (Bill $record, array $data): void {
                        try {
                            app(BillPaymentPostingService::class)->recordForReview($record, $data);
                            Notification::make()->title('Supplier payment recorded for review')->success()->send();
                        } catch (\DomainException|\RuntimeException $exception) {
                            Notification::make()->title('Cannot record payment')->body($exception->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->fetchSelectedRecords()
                        ->authorizeIndividualRecords(fn (Bill $record): bool => static::canDelete($record)),
                ]),
            ])
            ->defaultSort('bill_date', 'desc');
    }

    /** @return array<Component> */
    private static function paymentForm(): array
    {
        return [
            DatePicker::make('payment_date')->required()->default(today()),
            TextInput::make('amount')->required()->rules(['regex:/^(?:0|[1-9]\d{0,12})(?:\.\d{1,2})?$/D']),
            Select::make('payment_method')->options(['bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'check' => 'Cheque'])->required(),
            TextInput::make('reference_number')->maxLength(255),
        ];
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            DocumentsRelationManager::class,
            PaymentsRelationManager::class,
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListBills::route('/'),
            'create' => CreateBill::route('/create'),
            'edit' => EditBill::route('/{record}/edit'),
        ];
    }
}

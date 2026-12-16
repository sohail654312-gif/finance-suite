<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\VendorCredits;

use App\Filament\App\Resources\VendorCredits\Pages\CreateVendorCredit;
use App\Filament\App\Resources\VendorCredits\Pages\EditVendorCredit;
use App\Filament\App\Resources\VendorCredits\Pages\ListVendorCredits;
use App\Models\VendorCredit;
use App\Support\NativeDraftTaxPreview;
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
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class VendorCreditResource extends Resource
{
    #[\Override]
    protected static ?string $model = VendorCredit::class;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-refund';

    #[\Override]
    protected static ?int $navigationSort = 4;

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Vendors';

    #[\Override]
    protected static ?string $recordTitleAttribute = 'vendor_credit_number';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Credit Information')
                    ->schema([
                        Select::make('vendor_id')
                            ->relationship('vendor', 'name')
                            ->required()
                            ->searchable()
                            ->preload(),

                        TextInput::make('vendor_credit_number')
                            ->label('Credit #')
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn ($record): bool => $record !== null),

                        DatePicker::make('credit_date')
                            ->required()
                            ->default(now()),

                        Select::make('bill_id')
                            ->relationship('bill', 'bill_number')
                            ->label('Original Bill')
                            ->searchable()
                            ->preload(),

                        Select::make('reason')
                            ->required()
                            ->options([
                                'product_return' => 'Product Return',
                                'billing_error' => 'Billing Error',
                                'overpayment' => 'Overpayment',
                                'discount' => 'Discount',
                                'other' => 'Other',
                            ]),

                        Select::make('tax_rate_id')
                            ->relationship('taxRate', 'name')
                            ->live()
                            ->afterStateUpdated(fn ($state, callable $set, $get) => $set('tax_amount', NativeDraftTaxPreview::amount($state, $get('subtotal_amount')))),
                    ])
                    ->columns(2),

                Section::make('Line Items')
                    ->schema([
                        Repeater::make('items')
                            ->relationship()
                            ->schema([
                                Select::make('account_id')
                                    ->relationship('account', 'account_name')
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
                            ->columns(5)
                            ->defaultItems(1)
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['description'] ?? null),
                    ]),

                Section::make('Totals')
                    ->schema([
                        TextInput::make('subtotal_amount')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('$'),

                        TextInput::make('tax_amount')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('$'),

                        TextInput::make('total_amount')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('$'),

                        TextInput::make('amount_applied')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('$'),

                        TextInput::make('amount_remaining')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('$')
                            ->visible(fn ($record): bool => $record !== null),
                    ])
                    ->columns(3),

                Section::make('Applications')
                    ->schema([
                        Repeater::make('applications')
                            ->relationship()
                            ->disabled()
                            ->dehydrated(false)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->schema([
                                Select::make('bill_id')
                                    ->relationship('bill', 'bill_number')
                                    ->required()
                                    ->searchable()
                                    ->preload(),
                                TextInput::make('amount_applied')
                                    ->numeric()
                                    ->required()
                                    ->prefix('$'),
                                DatePicker::make('application_date')
                                    ->required()
                                    ->default(now()),
                            ])
                            ->columns(3)
                            ->collapsible()
                            ->visible(fn ($record): bool => $record !== null),
                    ]),

                Section::make('Additional Information')
                    ->schema([
                        Select::make('status')
                            ->options([
                                'open' => 'Open',
                                'partial' => 'Partial',
                                'applied' => 'Applied',
                                'void' => 'Void',
                            ])
                            ->default('open')
                            ->required(),

                        Textarea::make('notes')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->columns(1),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('vendor_credit_number')
                    ->label('Credit #')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('vendor.name')
                    ->label('Vendor')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('credit_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('total_amount')
                    ->label('Total')
                    ->money('USD')
                    ->sortable(),

                TextColumn::make('amount_remaining')
                    ->label('Remaining')
                    ->money('USD')
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'info' => 'open',
                        'warning' => 'partial',
                        'success' => 'applied',
                        'danger' => 'void',
                    ]),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'partial' => 'Partial',
                        'applied' => 'Applied',
                        'void' => 'Void',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('apply_to_bill')
                    ->label('Apply to Bill')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('success')
                    ->visible(fn ($record): bool => $record->amount_remaining > 0 && $record->status !== 'void')
                    ->form([
                        Select::make('bill_id')
                            ->label('Bill')
                            ->relationship('bill', 'bill_number', modifyQueryUsing: fn ($query, $record) => $query
                                ->where('team_id', $record->team_id)->where('vendor_id', $record->vendor_id)
                                ->whereNotIn('status', ['draft', 'void', 'paid'])->where('payment_status', '!=', 'paid'))
                            ->required()
                            ->searchable(),
                        TextInput::make('amount')
                            ->numeric()
                            ->minValue('0.01')
                            ->rules(['regex:/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/'])
                            ->required()
                            ->prefix('$')
                            ->maxValue(fn ($record) => $record->amount_remaining),
                    ])
                    ->requiresConfirmation()
                    ->action(function (VendorCredit $record, array $data): void {
                        try {
                            $record->applyToBill((int) $data['bill_id'], $data['amount']);
                            Notification::make()->title('Credit applied')->success()->send();
                        } catch (\DomainException $error) {
                            Notification::make()->title('Credit not applied')->body($error->getMessage())->danger()->send();
                        }
                    }),
                Action::make('void')
                    ->label('Void')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn ($record): bool => $record->status !== 'void')
                    ->requiresConfirmation()
                    ->action(function (VendorCredit $record): void {
                        try {
                            $record->void();
                            Notification::make()->title('Credit voided')->success()->send();
                        } catch (\DomainException $error) {
                            Notification::make()->title('Credit not voided')->body($error->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('credit_date', 'desc');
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
            'index' => ListVendorCredits::route('/'),
            'create' => CreateVendorCredit::route('/create'),
            'edit' => EditVendorCredit::route('/{record}/edit'),
        ];
    }
}

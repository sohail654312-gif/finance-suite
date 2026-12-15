<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DelayedCharges;

use App\Filament\App\Resources\DelayedCharges\Pages\CreateDelayedCharge;
use App\Filament\App\Resources\DelayedCharges\Pages\EditDelayedCharge;
use App\Filament\App\Resources\DelayedCharges\Pages\ListDelayedCharges;
use App\Models\DelayedCharge;
use App\Models\Invoice;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DelayedChargeResource extends Resource
{
    #[\Override]
    protected static ?string $model = DelayedCharge::class;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    #[\Override]
    protected static ?int $navigationSort = 6;

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    #[\Override]
    protected static ?string $recordTitleAttribute = 'description';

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
        return $record instanceof DelayedCharge && self::canChange($record) && parent::canEdit($record);
    }

    private static function canChange(DelayedCharge $record): bool
    {
        return (int) Filament::getTenant()?->getKey() === (int) $record->team_id
            && PersistedTeamAccess::canWriteRecord($record) && $record->isPending() && $record->invoice_id === null;
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Charge Information')
                    ->schema([
                        Select::make('customer_id')
                            ->relationship('customer', 'customer_name', modifyQueryUsing: fn (Builder $query): Builder => $query
                                ->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
                            ->required()
                            ->searchable()
                            ->preload(),

                        DatePicker::make('charge_date')
                            ->required()
                            ->default(now()),

                        Select::make('account_id')
                            ->relationship('account', 'account_name', modifyQueryUsing: fn (Builder $query): Builder => $query
                                ->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
                            ->label('Income Account')
                            ->searchable()
                            ->preload(),

                        TextInput::make('description')
                            ->required()
                            ->columnSpanFull(),

                        TextInput::make('quantity')
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set, $get): void {
                                $unitPrice = $get('unit_price') ?? 0;
                                $set('amount', $state * $unitPrice);
                            }),

                        TextInput::make('unit_price')
                            ->numeric()
                            ->minValue('0.01')
                            ->required()
                            ->prefix('Amount')
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set, $get): void {
                                $quantity = $get('quantity') ?? 1;
                                $set('amount', $quantity * $state);
                            }),

                        TextInput::make('amount')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('Amount'),
                    ])
                    ->columns(2),

                Section::make('Status & Notes')
                    ->schema([
                        Select::make('status')
                            ->options([
                                'pending' => 'Pending',
                                'invoiced' => 'Invoiced',
                                'void' => 'Void',
                            ])
                            ->default('pending')
                            ->disabled()
                            ->dehydrated(false),

                        Select::make('invoice_id')
                            ->relationship('invoice', 'invoice_number')
                            ->label('Added to Invoice')
                            ->searchable()
                            ->preload()
                            ->disabled()
                            ->visible(fn ($record): bool => $record !== null && $record->invoice_id),

                        Textarea::make('notes')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('customer.customer_name')
                    ->label('Customer')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('charge_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('description')
                    ->searchable()
                    ->limit(50),

                TextColumn::make('amount')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2).' (currency unknown)')
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'warning' => 'pending',
                        'success' => 'invoiced',
                        'danger' => 'void',
                    ]),

                TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'invoiced' => 'Invoiced',
                        'void' => 'Void',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('add_to_invoice')
                    ->label('Add to Invoice')
                    ->icon('heroicon-o-plus-circle')
                    ->color('success')
                    ->visible(fn (DelayedCharge $record): bool => self::canChange($record))
                    ->form([
                        Select::make('invoice_id')
                            ->label('Invoice')
                            ->options(fn (DelayedCharge $record): array => Invoice::query()
                                ->where('team_id', $record->team_id)->where('customer_id', $record->customer_id)
                                ->whereNull('journal_entry_id')->where('payment_status', 'pending')->where('approval_status', '!=', 'approved')
                                ->doesntHave('approvalRequest')->pluck('invoice_number', 'id')->all())
                            ->required()
                            ->searchable(),
                    ])
                    ->requiresConfirmation()
                    ->action(function (DelayedCharge $record, array $data): void {
                        abort_unless(self::canChange($record), 403);
                        try {
                            $record->addToInvoice((int) $data['invoice_id']);
                            Notification::make()->title('Charge added to draft invoice')->success()->send();
                        } catch (\DomainException $error) {
                            Notification::make()->title('Charge not added')->body($error->getMessage())->danger()->send();
                        }
                    }),
                Action::make('void')
                    ->label('Void')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (DelayedCharge $record): bool => self::canChange($record))
                    ->requiresConfirmation()
                    ->action(function (DelayedCharge $record): void {
                        abort_unless(self::canChange($record), 403);
                        try {
                            $record->void();
                        } catch (\DomainException $error) {
                            Notification::make()->title('Charge not voided')->body($error->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->defaultSort('charge_date', 'desc');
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
            'index' => ListDelayedCharges::route('/'),
            'create' => CreateDelayedCharge::route('/create'),
            'edit' => EditDelayedCharge::route('/{record}/edit'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\InventoryItems;

use App\Filament\App\Resources\InventoryItems\Pages\CreateInventoryItem;
use App\Filament\App\Resources\InventoryItems\Pages\EditInventoryItem;
use App\Filament\App\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Models\Account;
use App\Models\InventoryItem;
use App\Modules\Inventory\InventoryModule;
use App\Services\InventoryMovementService;
use App\Support\PersistedTeamAccess;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class InventoryItemResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Assets';

    #[\Override]
    protected static ?string $model = InventoryItem::class;

    // Gated by the Inventory module: disabling the module removes this resource
    // (access + navigation) without touching its code or data.
    #[\Override]
    public static function canAccess(): bool
    {
        return InventoryModule::isActive();
    }

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        $workspaceId = PersistedTeamAccess::selectedTeamId();
        $visibleId = $workspaceId !== null && (int) Filament::getTenant()?->getKey() === $workspaceId
            ? $workspaceId
            : -1;

        return parent::getEloquentQuery()->where('inventory_items.team_id', $visibleId);
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return self::hasWritablePanelWorkspace() && parent::canCreate();
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return $record instanceof InventoryItem && self::canRecordMovement($record) && parent::canEdit($record);
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return $record instanceof InventoryItem && self::canRecordMovement($record) && parent::canDelete($record);
    }

    #[\Override]
    public static function canDeleteAny(): bool
    {
        // Authorize every item instead of relying on a bulk workspace check.
        return false;
    }

    private static function hasWritablePanelWorkspace(): bool
    {
        $workspaceId = PersistedTeamAccess::selectedTeamId(write: true);

        return $workspaceId !== null && (int) Filament::getTenant()?->getKey() === $workspaceId;
    }

    #[\Override]
    public static function shouldRegisterNavigation(): bool
    {
        return InventoryModule::isActive();
    }

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('sku')
                    ->label('SKU')
                    ->required()
                    ->unique(ignoreRecord: true),
                Textarea::make('description')
                    ->rows(2)
                    ->columnSpanFull(),
                TextInput::make('unit_price')
                    ->numeric()
                    ->required(),
                TextInput::make('current_quantity')
                    ->numeric()
                    ->default(0)
                    ->required(),
                TextInput::make('reorder_point')
                    ->numeric()
                    ->default(0)
                    ->required(),
                Select::make('valuation_method')
                    ->options([
                        'fifo' => 'FIFO',
                        'lifo' => 'LIFO',
                        'average' => 'Average cost',
                    ])
                    ->default('fifo')
                    ->required(),
                Select::make('account_id')
                    ->label('Inventory account')
                    ->relationship('account', 'account_name')
                    ->searchable()
                    ->required(),
                Toggle::make('is_active')
                    ->default(true),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable(),
                TextColumn::make('current_quantity')
                    ->label('Qty')
                    ->sortable(),
                TextColumn::make('unit_price')
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('valuation_method')
                    ->badge(),
                IconColumn::make('is_active')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('recordPurchase')
                    ->visible(fn (InventoryItem $record): bool => self::canRecordMovement($record))
                    ->authorize(fn (InventoryItem $record): bool => self::canRecordMovement($record))
                    ->label('Record purchase')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->schema([
                        TextInput::make('quantity')->integer()->minValue(1)->required(),
                        TextInput::make('unit_cost')->numeric()->minValue(0)->required(),
                    ])
                    ->action(function (InventoryItem $record, array $data): void {
                        abort_unless(self::canRecordMovement($record), 403);
                        try {
                            app(InventoryMovementService::class)
                                ->recordPurchase($record, (int) $data['quantity'], (float) $data['unit_cost']);
                        } catch (DomainException $e) {
                            Notification::make()->title('Purchase not recorded')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Purchase recorded')->success()->send();
                    }),
                Action::make('recordSale')
                    ->visible(fn (InventoryItem $record): bool => self::canRecordMovement($record))
                    ->authorize(fn (InventoryItem $record): bool => self::canRecordMovement($record))
                    ->label('Record sale')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('warning')
                    ->schema([
                        TextInput::make('quantity')
                            ->integer()->minValue(1)
                            ->maxValue(fn (InventoryItem $record): int => $record->current_quantity)
                            ->required(),
                        Select::make('cogs_account_id')
                            ->label('COGS expense account')
                            ->options(fn () => self::movementExpenseAccounts()->pluck('account_name', 'id'))
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (InventoryItem $record, array $data): void {
                        abort_unless(self::canRecordMovement($record), 403);
                        $cogsAccount = self::movementExpenseAccounts()->whereKey($data['cogs_account_id'])->first();
                        abort_unless($cogsAccount !== null, 403);

                        try {
                            $result = app(InventoryMovementService::class)
                                ->recordSale($record, (int) $data['quantity'], $cogsAccount);
                        } catch (DomainException $e) {
                            Notification::make()->title('Sale not recorded')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Sale recorded')
                            ->body('COGS journal prepared: '.number_format($result['cogs'], 2))
                            ->success()
                            ->send();
                    }),
                DeleteAction::make()
                    ->visible(fn (InventoryItem $record): bool => self::canDelete($record))
                    ->authorize(fn (InventoryItem $record): bool => self::canDelete($record)),
            ]);
    }

    /** @return Builder<Account> */
    private static function movementExpenseAccounts(): Builder
    {
        return Account::query()
            ->where('team_id', PersistedTeamAccess::selectedTeamId(write: true) ?? -1)
            ->where('account_type', 'expense')
            ->where('is_active', true);
    }

    private static function canRecordMovement(InventoryItem $item): bool
    {
        return (int) Filament::getTenant()?->getKey() === (int) $item->getAttribute('team_id')
            && PersistedTeamAccess::canWriteRecord($item);
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListInventoryItems::route('/'),
            'create' => CreateInventoryItem::route('/create'),
            'edit' => EditInventoryItem::route('/{record}/edit'),
        ];
    }
}

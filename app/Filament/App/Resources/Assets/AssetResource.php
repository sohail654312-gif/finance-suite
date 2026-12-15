<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Assets;

use App\Filament\App\Resources\Assets\Pages\CreateAsset;
use App\Filament\App\Resources\Assets\Pages\DepreciationSchedulePage;
use App\Filament\App\Resources\Assets\Pages\EditAsset;
use App\Filament\App\Resources\Assets\Pages\ListAssets;
use App\Models\Asset;
use App\Modules\FixedAssets\FixedAssetsModule;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AssetResource extends Resource
{
    #[\Override]
    protected static ?string $model = Asset::class;

    // Gated by the FixedAssets module: disabling it removes this resource.
    #[\Override]
    public static function canAccess(): bool
    {
        return FixedAssetsModule::isActive();
    }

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

        return self::canAccess() && $teamId !== null && (int) Filament::getTenant()?->getKey() === $teamId && parent::canCreate();
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return $record instanceof Asset && self::canCalculate($record) && ! $record->depreciationCalculations()->exists()
            && parent::canEdit($record);
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return $record instanceof Asset && self::canCalculate($record) && ! $record->depreciationCalculations()->exists()
            && ! $record->assetAcquisitions()->exists() && parent::canDelete($record);
    }

    #[\Override]
    public static function shouldRegisterNavigation(): bool
    {
        return FixedAssetsModule::isActive();
    }

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    #[\Override]
    protected static ?int $navigationSort = 4;

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Assets';

    #[\Override]
    protected static ?string $recordTitleAttribute = 'asset_name';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Asset Details')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('asset_name')
                            ->required(),
                        TextInput::make('asset_cost')
                            ->numeric()
                            ->required()
                            ->step('0.01')
                            ->minValue('0'),
                        TextInput::make('useful_life_years')
                            ->integer()
                            ->required()
                            ->minValue(1),
                        TextInput::make('salvage_value')
                            ->numeric()
                            ->required()
                            ->step('0.01')
                            ->minValue('0'),
                        Select::make('depreciation_method')
                            ->options([
                                'straight_line' => 'Straight Line',
                                'reducing_balance' => 'Reducing Balance',
                            ])
                            ->required(),
                        DatePicker::make('acquisition_date')
                            ->required(),
                    ]),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('asset_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('asset_cost')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2).' (currency unknown)')
                    ->sortable(),
                TextColumn::make('useful_life_years')
                    ->sortable(),
                TextColumn::make('depreciation_method')
                    ->sortable(),
                TextColumn::make('salvage_value')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2).' (currency unknown)')
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('calculate_depreciation')
                    ->visible(fn (Asset $record): bool => self::canCalculate($record))
                    ->action(function (Asset $record): void {
                        abort_unless(self::canCalculate($record), 403);
                        try {
                            $record->calculateDepreciation();
                        } catch (\DomainException $error) {
                            Notification::make()->title('Depreciation not calculated')->body($error->getMessage())->danger()->send();
                        }
                    })
                    ->button()
                    ->label('Calculate Depreciation'),
                Action::make('view_schedule')
                    ->url(fn (Asset $record): string => self::getUrl('depreciation-schedule', ['record' => $record]))
                    ->button()
                    ->label('View Schedule'),
            ]);
    }

    private static function canCalculate(Asset $record): bool
    {
        return self::canAccess() && (int) Filament::getTenant()?->getKey() === (int) $record->team_id
            && PersistedTeamAccess::canWriteRecord($record);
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
            'index' => ListAssets::route('/'),
            'create' => CreateAsset::route('/create'),
            'edit' => EditAsset::route('/{record}/edit'),
            'depreciation-schedule' => DepreciationSchedulePage::route('/{record}/depreciation-schedule'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Accounts;

use App\Filament\App\Resources\Accounts\Pages\CreateAccount;
use App\Filament\App\Resources\Accounts\Pages\EditAccount;
use App\Filament\App\Resources\Accounts\Pages\ListAccounts;
use App\Models\Account;
use App\Support\PersistedTeamAccess;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class AccountResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    /** @return Builder<Account> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1);
    }

    public static function canCreate(): bool
    {
        return PersistedTeamAccess::selectedTeamId(write: true) !== null && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return PersistedTeamAccess::canWriteRecord($record) && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof Account && PersistedTeamAccess::canWriteRecord($record)
            && ! $record->journalEntryLines()->exists() && ! $record->transactions()->exists()
            && ! $record->children()->exists() && parent::canDelete($record);
    }

    private static function hasPostedHistory(?Account $record): bool
    {
        return $record !== null && $record->journalEntryLines()->whereHas('journalEntry', fn ($query) => $query->where('is_posted', true))->exists();
    }

    protected static string|\UnitEnum|null $navigationGroup = 'Accounting';

    #[\Override]
    protected static ?string $model = Account::class;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('account_number')
                    ->required()->integer()->minValue(1)->maxValue(2147483647)
                    ->rules(fn (?Account $record): array => [Rule::unique('accounts', 'account_number')
                        ->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)->ignore($record?->getKey())])
                    ->disabled(fn (?Account $record): bool => self::hasPostedHistory($record)),
                TextInput::make('account_name')->required()->maxLength(255),
                Select::make('account_type')->required()->options([
                    'asset' => 'Asset', 'bank' => 'Bank', 'cash' => 'Cash', 'current_asset' => 'Current asset',
                    'fixed_asset' => 'Fixed asset', 'other_asset' => 'Other asset', 'liability' => 'Liability',
                    'current_liability' => 'Current liability', 'long_term_liability' => 'Long-term liability',
                    'equity' => 'Equity', 'revenue' => 'Revenue', 'expense' => 'Expense', 'cost_of_goods_sold' => 'Cost of goods sold',
                ])->disabled(fn (?Account $record): bool => self::hasPostedHistory($record)),
                Select::make('normal_balance')->required()->options(['debit' => 'Debit', 'credit' => 'Credit'])
                    ->disabled(fn (?Account $record): bool => self::hasPostedHistory($record)),
                TextInput::make('balance')->label('Posted balance cache')->disabled()->dehydrated(false),
                TextInput::make('opening_balance')->disabled()->dehydrated(false)
                    ->helperText('Use a balanced opening journal to record opening funds.'),
                Toggle::make('is_active')->default(true),
                Textarea::make('description')->maxLength(2000),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('account_number')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('account_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('account_type'),
                TextColumn::make('balance'),
                TextColumn::make('user.name')
                    ->label('User')
                    ->searchable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->fetchSelectedRecords()
                        ->authorizeIndividualRecords(fn (Account $record): bool => static::canDelete($record)),
                ]),
            ]);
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
            'index' => ListAccounts::route('/'),
            'create' => CreateAccount::route('/create'),
            'edit' => EditAccount::route('/{record}/edit'),
        ];
    }
}

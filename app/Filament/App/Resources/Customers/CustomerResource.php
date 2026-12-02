<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Customers;

use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Customers\Pages\EditCustomer;
use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use App\Notifications\PortalAccessNotification;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CustomerResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    #[\Override]
    protected static ?string $model = Customer::class;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static bool $isScopedToTenant = false;

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('customers.team_id', PersistedTeamAccess::selectedTeamId() ?? -1);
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
        return $record instanceof Customer && PersistedTeamAccess::canWriteRecord($record)
            && ! $record->hasCreditApplicationHistory() && ! $record->hasPostedReceivableHistory() && parent::canDelete($record);
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('customer_name')
                    ->required()
                    ->maxLength(255)
                    ->helperText(fn (?Customer $record): ?string => $record !== null && ($record->hasCreditApplicationHistory() || $record->hasPostedReceivableHistory())
                        ? 'This customer is retained with its financial history.' : null),
                TextInput::make('customer_last_name')->required()->maxLength(255),
                TextInput::make('customer_address')->required()->maxLength(255),
                TextInput::make('customer_email')->required()->email()->maxLength(255)->unique(ignoreRecord: true),
                TextInput::make('customer_phone')
                    ->required()->tel()->maxLength(255)->unique(ignoreRecord: true),
                TextInput::make('customer_city')->required()->maxLength(255),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('customer_name')
                    ->searchable()
                    ->sortable()
                    ->label('First Name'),
                TextColumn::make('customer_last_name')
                    ->searchable()
                    ->sortable()
                    ->label('Last Name'),
                TextColumn::make('customer_email')
                    ->searchable()
                    ->sortable()
                    ->label('Email'),
                TextColumn::make('customer_phone')
                    ->label('Phone'),
                TextColumn::make('customer_city')
                    ->searchable()
                    ->label('City'),
                TextColumn::make('current_balance')
                    ->money('USD')
                    ->sortable()
                    ->label('Balance'),
                TextColumn::make('credit_limit')
                    ->money('USD')
                    ->sortable()
                    ->label('Credit Limit'),
                IconColumn::make('credit_hold')
                    ->boolean()
                    ->label('On Hold'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('customer_city')
                    ->label('City')
                    ->options(fn () => Customer::distinct()->pluck('customer_city', 'customer_city')->toArray()),
                TernaryFilter::make('credit_hold')
                    ->label('Credit Status')
                    ->placeholder('All Customers')
                    ->trueLabel('On Credit Hold')
                    ->falseLabel('Not On Hold'),
                Filter::make('over_credit_limit')
                    ->label('Over Credit Limit')
                    ->query(fn ($query) => $query->whereRaw('current_balance >= credit_limit AND credit_limit > 0')),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('sendPortalInvite')
                    ->label('Portal invite')
                    ->icon('heroicon-o-envelope')
                    ->requiresConfirmation()
                    ->action(fn (Customer $record) => $record->notify(new PortalAccessNotification('customer'))),
                DeleteAction::make()
                    ->visible(fn (Customer $record): bool => static::canDelete($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->fetchSelectedRecords()
                        ->authorizeIndividualRecords(fn (Customer $record): bool => static::canDelete($record)),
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
            'index' => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'edit' => EditCustomer::route('/{record}/edit'),
        ];
    }
}

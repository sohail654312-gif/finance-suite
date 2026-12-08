<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\Bills;

use App\Filament\Vendor\Resources\Bills\Pages\ListPortalBills;
use App\Models\Bill;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * The vendor's own bills — read-only, scoped to the logged-in vendor.
 */
class PortalBillResource extends Resource
{
    #[\Override]
    protected static ?string $model = Bill::class;

    protected static bool $isScopedToTenant = false;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    #[\Override]
    protected static ?string $navigationLabel = 'My Bills';

    #[\Override]
    protected static ?string $modelLabel = 'bill';

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('vendor_id', Auth::guard('vendor')->id());
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    #[\Override]
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    #[\Override]
    public static function canView(Model $record): bool
    {
        $vendorId = Auth::guard('vendor')->id();

        return $record instanceof Bill && $vendorId !== null && (string) $record->vendor_id === (string) $vendorId;
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('bill_number')->searchable()->weight(FontWeight::Bold),
                TextColumn::make('bill_date')->date()->sortable(),
                TextColumn::make('due_date')->date()->sortable(),
                TextColumn::make('total_amount')->money()->sortable(),
                TextColumn::make('amount_paid')->money()->sortable(),
                TextColumn::make('payment_status')->badge(),
            ])
            ->defaultSort('bill_date', 'desc')
            ->emptyStateHeading('No bills yet')
            ->recordActions([
                Action::make('details')
                    ->label('Details')
                    ->authorize(fn (Bill $record): bool => static::canView($record))
                    ->modal()
                    ->modalHeading('Bill details')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema([
                        TextEntry::make('bill_number'),
                        TextEntry::make('bill_date')->date(),
                        TextEntry::make('due_date')->date()->placeholder('—'),
                        TextEntry::make('total_amount')->money(),
                        TextEntry::make('amount_paid')->money(),
                        TextEntry::make('payment_status')->badge(),
                    ]),
            ])
            ->toolbarActions([]);
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListPortalBills::route('/'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Bills\RelationManagers;

use App\Filament\App\Actions\SubmitGeneratedJournal;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Services\BillPaymentPostingService;
use App\Services\SupplierPaymentCorrectionPreview;
use App\Support\BillDisplayCurrency;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Bill && PersistedTeamAccess::selectedTeamId() === (int) $ownerRecord->team_id
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas('bill',
            fn (Builder $bills): Builder => $bills->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1))
            ->with('journalEntry.lines.account.currency'))->columns([
            TextColumn::make('payment_date')->date(),
            TextColumn::make('amount')->label('Recorded amount')
                ->formatStateUsing(function (string $state, BillPayment $record): string {
                    /** @var Bill $bill */
                    $bill = $this->getOwnerRecord();

                    return BillDisplayCurrency::label($state, BillDisplayCurrency::forPayment($record, $bill));
                }),
            TextColumn::make('payment_method'),
            TextColumn::make('reference_number'),
            TextColumn::make('approval_status')->badge(),
            IconColumn::make('posted')->boolean()->getStateUsing(fn (BillPayment $record): bool => $record->journal_entry_id !== null),
        ])->recordActions([
            Action::make('previewCorrection')->label('Preview correction')
                ->visible(fn (BillPayment $record): bool => $record->journal_entry_id !== null && PersistedTeamAccess::canWriteRecord($record))
                ->authorize(fn (BillPayment $record): bool => $record->journal_entry_id !== null && PersistedTeamAccess::canWriteRecord($record))
                ->modalHeading('Supplier payment correction preview')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->schema([
                    DatePicker::make('effective_date')->label('Proposed effective date')->live(),
                    View::make('filament.finance.supplier-payment-correction-preview')
                        ->viewData(function (Get $get, BillPayment $record): array {
                            abort_unless(PersistedTeamAccess::canWriteRecord($record), 403);
                            $date = $get('effective_date');
                            if (! is_string($date) || $date === '') {
                                return ['result' => null, 'dateInvalid' => false];
                            }

                            try {
                                return ['result' => app(SupplierPaymentCorrectionPreview::class)->inspect($record->getKey(), $date),
                                    'dateInvalid' => false];
                            } catch (ValidationException) {
                                return ['result' => null, 'dateInvalid' => true];
                            }
                        }),
                ]),
            Action::make('submitForApproval')->label('Submit for review')->requiresConfirmation()
                ->visible(fn (BillPayment $record): bool => $record->journal_entry_id === null && PersistedTeamAccess::canWriteRecord($record))
                ->action(function (BillPayment $record): void {
                    abort_unless(PersistedTeamAccess::canWriteRecord($record), 403);
                    try {
                        $record->submitForApproval();
                        Notification::make()->title('Payment review submission processed')->success()->send();
                    } catch (\DomainException|\RuntimeException $exception) {
                        Notification::make()->title('Cannot submit payment')->body($exception->getMessage())->danger()->send();
                    }
                }),
            SubmitGeneratedJournal::make(),
            Action::make('postToLedger')->label('Post approved payment')->requiresConfirmation()
                ->visible(fn (BillPayment $record): bool => $record->journal_entry_id === null && PersistedTeamAccess::canWriteRecord($record))
                ->action(function (BillPayment $record): void {
                    abort_unless(PersistedTeamAccess::canWriteRecord($record), 403);
                    try {
                        app(BillPaymentPostingService::class)->post($record);
                        Notification::make()->title('Supplier payment posted')->success()->send();
                    } catch (\DomainException|\RuntimeException $exception) {
                        Notification::make()->title('Cannot post payment')->body($exception->getMessage())->danger()->send();
                    }
                }),
        ])->defaultSort('payment_date', 'desc');
    }
}

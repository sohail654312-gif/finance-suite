<?php

declare(strict_types=1);

namespace App\Filament\App\Actions;

use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\InvoicePostingService;
use App\Services\PaymentPostingService;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

final class SubmitGeneratedJournal
{
    public static function make(): Action
    {
        return Action::make('submitGeneratedJournal')
            ->label('Submit ledger journal for review')
            ->requiresConfirmation()
            ->modalDescription('An independent reviewer can inspect the generated debit and credit lines in Pending Approvals.')
            ->visible(fn (Invoice|Bill|Payment|BillPayment $record): bool => $record->journal_entry_id === null && PersistedTeamAccess::canWriteRecord($record))
            ->action(function (Invoice|Bill|Payment|BillPayment $record): void {
                try {
                    $entry = match (true) {
                        $record instanceof Invoice => app(InvoicePostingService::class)->submitJournalForApproval($record),
                        $record instanceof Bill => app(BillPostingService::class)->submitJournalForApproval($record),
                        $record instanceof Payment => app(PaymentPostingService::class)->submitJournalForApproval($record),
                        $record instanceof BillPayment => app(BillPaymentPostingService::class)->submitJournalForApproval($record),
                    };
                    Notification::make()->title('Journal '.$entry->entry_number.' submitted for review')->success()->send();
                } catch (\RuntimeException|\DomainException $exception) {
                    Notification::make()->title('Cannot submit generated journal')->body($exception->getMessage())->danger()->send();
                }
            });
    }
}

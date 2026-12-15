<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Services\GeneratedJournalReview;

final class BillDisplayCurrency
{
    public static function forBill(Bill $bill): ?string
    {
        if ($bill->journal_entry_id !== null) {
            return self::postedCurrency($bill->journalEntry, (int) $bill->team_id, 'bill:'.$bill->getKey());
        }

        return self::code($bill->team?->accounting_setup['currency'] ?? null);
    }

    public static function forPayment(BillPayment $payment, Bill $bill): ?string
    {
        if ($payment->journal_entry_id !== null) {
            return self::postedCurrency($payment->journalEntry, (int) $bill->team_id, 'bill-payment:'.$payment->getKey());
        }

        return self::forBill($bill);
    }

    public static function forInvoice(Invoice $invoice): ?string
    {
        if ($invoice->journal_entry_id === null) {
            return self::code($invoice->team?->accounting_setup['currency'] ?? null);
        }

        $entry = $invoice->journalEntry;
        if ($entry === null || $entry->memo !== 'Invoice '.$invoice->invoice_number
            || ($entry->generated_source !== null && $entry->generated_source !== GeneratedJournalReview::sourceKey($invoice))) {
            return null;
        }

        return self::postedCurrency($entry, (int) $invoice->team_id, (string) $invoice->getKey());
    }

    public static function label(string $amount, ?string $currency): string
    {
        return $currency === null ? $amount.' (currency unknown)' : $currency.' '.$amount;
    }

    private static function postedCurrency(?JournalEntry $entry, int $teamId, string $reference): ?string
    {
        if ($entry === null || ! $entry->is_posted || (int) $entry->team_id !== $teamId || $entry->reference_number !== $reference) {
            return null;
        }

        $currency = null;
        foreach ($entry->lines as $line) {
            $account = $line->getRelationValue('account');
            if (! $account instanceof Account || (int) $account->team_id !== $teamId) {
                return null;
            }

            $code = self::code($account->currency?->code);
            if ($code === null || ($currency !== null && $code !== $currency)) {
                return null;
            }

            $currency = $code;
        }

        return $currency;
    }

    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z]{3}$/D', $value) === 1 ? $value : null;
    }
}

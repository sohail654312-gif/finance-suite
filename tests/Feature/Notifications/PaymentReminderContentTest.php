<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Invoice;
use App\Notifications\PaymentReminderNotification;

it('uses only the actual due date and never quotes an unverified balance in an invoice reminder', function (?string $dueDate): void {
    $customer = Customer::factory()->make(['customer_name' => 'Synthetic Customer']);
    $invoice = Invoice::factory()->make([
        'invoice_date' => '2026-10-07', 'due_date' => $dueDate, 'total_amount' => '53.40',
    ]);
    $invoice->id = 84;
    $invoice->setRelation('customer', $customer);
    $reminder = new PaymentReminderNotification($invoice);

    $mail = $reminder->toMail($customer);
    $sms = $reminder->toSms($customer);
    $mailText = implode(' ', $mail->introLines);
    expect($mail->subject)->toBe('Payment Reminder - Invoice #84')
        ->and($mail->greeting)->toBe('Hello Synthetic Customer')
        ->and($mail->actionUrl)->toBe(url('/invoices/84'))
        ->and($mailText)->toContain('review the invoice for the current balance')
        ->and($sms)->toContain('invoice #84')
        ->and($mailText)->not->toContain('53.40', '2026-10-07', 'Amount due:')
        ->and($sms)->not->toContain('53.40', '2026-10-07', '$');
    foreach ([$mailText, $sms] as $message) {
        expect(str_contains($message, 'Due date:'))->toBe($dueDate !== null);
        if ($dueDate !== null) {
            expect($message)->toContain($dueDate);
        }
    }
})->with(['recorded due date' => ['2026-11-07'], 'no due date' => [null]]);

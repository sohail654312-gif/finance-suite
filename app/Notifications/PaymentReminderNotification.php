<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Invoice;
use App\Notifications\Concerns\ResolvesChannels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use ResolvesChannels;

    public function __construct(protected Invoice $invoice) {}

    public function via($notifiable): array
    {
        return $this->channelsFor($notifiable);
    }

    public function toSms($notifiable): string
    {
        $dueDate = $this->invoice->due_date?->format('Y-m-d');
        $message = 'Payment reminder for invoice #'.$this->invoice->id.'.';

        return $dueDate === null ? $message : $message.' Due date: '.$dueDate.'.';
    }

    public function toMail($notifiable): MailMessage
    {
        $message = (new MailMessage())
            ->subject('Payment Reminder - Invoice #'.$this->invoice->id)
            ->greeting('Hello '.$this->invoice->customer->customer_name)
            ->line('This is a payment reminder for Invoice #'.$this->invoice->id.'.');

        if ($this->invoice->due_date !== null) {
            $message->line('Due date: '.$this->invoice->due_date->format('Y-m-d'));
        }

        // The invoice total alone is not sufficient evidence of a current
        // balance or transaction currency. Present neither as a payment demand.
        return $message
            ->line('Please review the invoice for the current balance.')
            ->action('View Invoice', url('/invoices/'.$this->invoice->id))
            ->line('Thank you for your business!');
    }
}

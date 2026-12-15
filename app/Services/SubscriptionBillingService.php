<?php

// src/app/Services/SubscriptionBillingService.php
declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SubscriptionBillingService
{
    private const SAFETY_CAP = 120;

    public function generateDueInvoices(Subscription $subscription): int
    {
        $today = today();
        $count = 0;

        while ($count < self::SAFETY_CAP) {
            $billed = DB::transaction(function () use ($subscription, $today): bool {
                $current = Subscription::query()->lockForUpdate()->find($subscription->getKey());
                if ($current === null || $current->status !== 'active' || $current->next_billing_date === null
                    || $current->next_billing_date->gt($today)) {
                    return false;
                }

                $plan = $current->plan;
                if ($plan === null) {
                    return false;
                }

                $cycleDate = $current->next_billing_date->copy();
                $invoice = Invoice::create([
                    'customer_id' => $current->customer_id,
                    'invoice_date' => $cycleDate,
                    'due_date' => $cycleDate->copy()->addDays(30),
                    'total_amount' => $plan->amount,
                    'payment_status' => 'pending',
                    'team_id' => $current->team_id,
                ]);
                if (! $invoice->exists) {
                    throw new \RuntimeException('The draft billing invoice could not be saved.');
                }

                $line = $invoice->items()->create([
                    'description' => $plan->name,
                    'quantity' => 1,
                    'unit_price' => $plan->amount,
                    'amount' => $plan->amount,
                    'tax_amount' => 0,
                ]);
                if (! $line->exists) {
                    throw new \RuntimeException('The draft billing line could not be saved.');
                }

                $current->last_billed_at = $cycleDate;
                $current->next_billing_date = $this->nextDate($cycleDate, (string) $plan->interval);
                if (! $current->save()) {
                    throw new \RuntimeException('The draft billing cycle could not be saved.');
                }

                return true;
            });

            if (! $billed) {
                break;
            }

            $subscription->refresh();
            $count++;
        }

        return $count;
    }

    private function nextDate(Carbon $from, string $interval): Carbon
    {
        return match ($interval) {
            'daily' => $from->copy()->addDay(),
            'weekly' => $from->copy()->addWeek(),
            'yearly' => $from->copy()->addYear(),
            default => $from->copy()->addMonth(),
        };
    }
}

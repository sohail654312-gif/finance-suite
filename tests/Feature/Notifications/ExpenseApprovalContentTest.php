<?php

declare(strict_types=1);

use App\Models\Expense;
use App\Models\User;
use App\Notifications\ExpenseApprovalNotification;

it('keeps an expense decision and its reason consistent in mail and in-app records', function (string $status): void {
    $recipient = User::factory()->make(['name' => 'Synthetic Recipient']);
    $expense = new Expense([
        'amount' => '18.42', 'description' => 'Synthetic office supplies', 'date' => '2026-12-07',
        'approved_by' => 97, 'approved_at' => '2026-12-08 09:00:00',
        'rejection_reason' => $status === 'rejected' ? 'Receipt needs review' : null,
    ]);
    $expense->id = 42;
    $notice = new ExpenseApprovalNotification($expense, $status);

    $mail = $notice->toMail($recipient);
    expect($mail->subject)->toBe("Expense {$status}")
        ->and($mail->introLines)->toContain("Your expense has been {$status}.", 'Amount: 18.42', 'Date: 2026-12-07');
    expect(in_array('Reason: Receipt needs review', $mail->introLines, true))->toBe($status === 'rejected');
    expect($notice->toArray($recipient))->toMatchArray([
        'expense_id' => 42, 'status' => $status, 'amount' => '18.42', 'reason' => $expense->rejection_reason, 'approved_by' => 97,
    ]);
    expect($notice->toSms($recipient))->toBe("Your expense of 18.42 has been {$status}.");
})->with(['approved', 'rejected']);

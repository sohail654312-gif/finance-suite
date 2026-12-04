<?php

declare(strict_types=1);

namespace Liberu\Accounting\JournalApprovals\Actions;

use Illuminate\Support\Facades\DB;
use Liberu\Accounting\JournalApprovals\Exceptions\InvalidApproval;
use Liberu\Accounting\JournalApprovals\Models\ApprovalThreshold;

final class ConfigureThreshold
{
    public function handle(array $attributes): ApprovalThreshold
    {
        $rawAmount = $attributes['minimum_amount'] ?? null;
        $amount = is_float($rawAmount) && is_finite($rawAmount) ? json_encode($rawAmount, JSON_THROW_ON_ERROR)
            : ((is_string($rawAmount) || is_int($rawAmount)) ? (string) $rawAmount : '');
        $rawRequired = $attributes['required_approvals'] ?? 1;
        $required = (is_int($rawRequired) || is_string($rawRequired)) ? filter_var($rawRequired, FILTER_VALIDATE_INT) : false;
        if (blank($attributes['journal_type'] ?? null) || ! preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D', $amount) || blank($attributes['reviewer_role'] ?? null)
            || (is_float($rawAmount) && (float) $amount !== $rawAmount)
            || $required === false || $required < 1 || $required > 4294967295) {
            throw new InvalidApproval('Threshold requires journal type, non-negative amount, and reviewer role.');
        }
        $amount = bcadd($amount, '0', 2);

        return DB::transaction(function () use ($attributes, $amount, $required): ApprovalThreshold {
            $threshold = ApprovalThreshold::updateOrCreate(['team_id' => $attributes['team_id'] ?? null, 'journal_type' => $attributes['journal_type']], ['minimum_amount' => $amount, 'reviewer_role' => $attributes['reviewer_role'], 'required_approvals' => $required, 'emergency_allowed' => $attributes['emergency_allowed'] ?? false, 'active' => $attributes['active'] ?? true, 'metadata' => $attributes['metadata'] ?? null]);
            if (bccomp((string) $threshold->minimum_amount, $amount, 2) !== 0) {
                throw new InvalidApproval('The database cannot preserve the threshold amount exactly.');
            }

            return $threshold;
        });
    }
}

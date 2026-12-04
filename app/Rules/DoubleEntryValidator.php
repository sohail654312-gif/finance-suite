<?php

declare(strict_types=1);

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Database\Eloquent\Model;

class DoubleEntryValidator implements Rule
{
    public function __construct(protected mixed $lines = null) {}

    public function passes(mixed $attribute, mixed $value): bool
    {
        if ($this->lines !== null) {
            if (! is_iterable($this->lines)) {
                return false;
            }
            $totals = self::totals($this->lines);

            return $totals !== null && $totals['valid_lines'] && bccomp($totals['debits'], $totals['credits'], 2) === 0;
        }
        $debit = self::amount(request()->input('debit_amount', 0));
        $credit = self::amount(request()->input('credit_amount', 0));

        return $debit !== null && $credit !== null && bccomp($debit, $credit, 2) === 0;
    }

    /**
     * @param  iterable<mixed>  $lines
     * @return array{debits: string, credits: string, valid_lines: bool}|null
     */
    public static function totals(iterable $lines): ?array
    {
        $debits = '0.00';
        $credits = '0.00';
        $valid = true;
        foreach ($lines as $line) {
            if (! is_array($line) && ! is_object($line)) {
                return null;
            }
            $fields = $line instanceof Model ? $line->getAttributes() : (array) $line;
            $debit = self::amount($fields['debit_amount'] ?? 0);
            $credit = self::amount($fields['credit_amount'] ?? 0);
            if ($debit === null || $credit === null) {
                return null;
            }
            $valid = $valid && ((bccomp($debit, '0.00', 2) > 0) !== (bccomp($credit, '0.00', 2) > 0));
            $debits = bcadd($debits, $debit, 2);
            $credits = bcadd($credits, $credit, 2);
        }

        return ['debits' => $debits, 'credits' => $credits, 'valid_lines' => $valid];
    }

    private static function amount(mixed $amount): ?string
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || (is_float($amount) && ! is_finite($amount))
            || ! preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', (string) $amount)) {
            return null;
        }

        return bcadd((string) $amount, '0.00', 2);
    }

    public function message(): string
    {
        return 'Total debits must equal total credits using exact non-negative cents and one positive side per line. This transaction does not adhere to double-entry accounting principles.';
    }
}

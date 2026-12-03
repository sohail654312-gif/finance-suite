<?php

declare(strict_types=1);

use App\Models\JournalEntryLine;
use App\Rules\DoubleEntryValidator;

it('balances high precision cents without rounding intermediate totals', function (): void {
    $lines = [
        ['debit_amount' => '9999999999999.99'], ['debit_amount' => '0.01'],
        (object) ['credit_amount' => '9999999999999.99'], (object) ['credit_amount' => '0.01'],
    ];
    expect(DoubleEntryValidator::totals($lines))->toBe(['debits' => '10000000000000.00', 'credits' => '10000000000000.00', 'valid_lines' => true]);
    expect((new DoubleEntryValidator($lines))->passes('lines', $lines))->toBeTrue();
    $lines[3]->credit_amount = '0.02';
    expect((new DoubleEntryValidator($lines))->passes('lines', $lines))->toBeFalse();
});

it('rejects amounts that would be silently rounded or coerced', function (mixed $amount): void {
    $lines = [['debit_amount' => $amount], ['credit_amount' => $amount]];
    expect((new DoubleEntryValidator($lines))->passes('lines', $lines))->toBeFalse();
})->with(['fractional cent' => ['0.001'], 'negative' => ['-1.00'], 'scientific' => ['1e2'], 'nonfinite' => [INF],
    'not a number' => [NAN], 'array' => [[]], 'boolean' => [true], 'too large' => ['10000000000000.00'], 'whitespace' => [' 1.00']]);

it('inspects raw model attributes before decimal accessors can round them', function (): void {
    $debit = new JournalEntryLine(['debit_amount' => '0.101', 'credit_amount' => '0.00']);
    $credit = new JournalEntryLine(['debit_amount' => '0.00', 'credit_amount' => '0.10']);
    expect((new DoubleEntryValidator([$debit, $credit]))->passes('lines', null))->toBeFalse();
});

it('rejects a positive value on both sides or an empty row even when totals balance', function (): void {
    expect((new DoubleEntryValidator([['debit_amount' => '1.00', 'credit_amount' => '1.00']]))->passes('lines', null))->toBeFalse()
        ->and((new DoubleEntryValidator([[]]))->passes('lines', null))->toBeFalse()
        ->and((new DoubleEntryValidator([42]))->passes('lines', null))->toBeFalse()
        ->and((new DoubleEntryValidator('malformed'))->passes('lines', null))->toBeFalse();
});

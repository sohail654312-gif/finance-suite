<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\FinancialStatementService;
use App\Services\TeamManagementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('bounds cash-flow lookups without losing cent precision or activity across chunk boundaries', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());

    $bank = Account::factory()->create([
        'team_id' => $team->id, 'account_number' => 1000, 'account_type' => 'bank',
        'normal_balance' => 'debit', 'opening_balance' => '0.02', 'balance' => '0.02',
    ]);
    $revenue = Account::factory()->create([
        'team_id' => $team->id, 'account_number' => 4000, 'account_type' => 'revenue',
        'normal_balance' => 'credit', 'opening_balance' => '0.02', 'balance' => '0.02',
    ]);

    $post = function (int $n) use ($team, $owner, $bank, $revenue): void {
        $journal = JournalEntry::factory()->create([
            'team_id' => $team->id, 'user_id' => $owner->id, 'entry_date' => '2026-02-10',
            'entry_number' => 'CASH-BUDGET-'.$n, 'entry_type' => 'general', 'cash_flow_activity' => 'operating',
        ]);
        $journal->lines()->createMany([
            ['account_id' => $bank->id, 'debit_amount' => '0.11', 'credit_amount' => '0.00'],
            ['account_id' => $revenue->id, 'debit_amount' => '0.00', 'credit_amount' => '0.11'],
        ]);
        $journal->post();
    };

    $measure = static function (): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $out = app(FinancialStatementService::class)->cashFlowStatement(Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28'));

            return [$out, count(DB::getQueryLog())];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $post(1);
    [$small, $smallQueries] = $measure();
    foreach (range(2, 225) as $i) {
        $post($i);
    }
    [$larger, $largerQueries] = $measure();
    foreach (range(226, 525) as $i) {
        $post($i);
    }
    [$acrossBatch, $acrossBatchQueries] = $measure();

    expect($small['ending_cash'])->toBe('0.13')
        ->and($larger['beginning_cash'])->toBe('0.02')
        ->and($larger['ending_cash'])->toBe('24.77')
        ->and($larger['operating_activities']['cash_receipts'])->toBe('24.75')
        ->and($larger['reconciliation_variance'])->toBe('0.00')
        ->and($larger['classification_complete'])->toBeTrue()
        ->and($largerQueries)->toBeLessThanOrEqual($smallQueries + 1)
        ->and($acrossBatch['ending_cash'])->toBe('57.77')
        ->and($acrossBatch['operating_activities']['cash_receipts'])->toBe('57.75')
        ->and($acrossBatch['reconciliation_variance'])->toBe('0.00')
        ->and($acrossBatchQueries)->toBeLessThanOrEqual($smallQueries + 2);
    Http::assertNothingSent();
});

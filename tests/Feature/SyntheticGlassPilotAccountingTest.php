<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\BankStatement;
use App\Models\Currency;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BankLedgerReconciliation;
use App\Services\BankStatementImportService;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\InventoryMovementService;
use App\Services\InventoryService;
use App\Services\TeamManagementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

it('replays the fictional glass shop through native stock, journals and read-only bank review', function (): void {
    Http::preventStrayRequests();
    $input = json_decode(file_get_contents(__DIR__.'/../Fixtures/synthetic-glass-pilot.json'), true, flags: JSON_THROW_ON_ERROR);
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $currency = Currency::factory()->create(['code' => 'PKR', 'symbol' => 'Rs', 'name' => 'Pakistani Rupee', 'is_default' => true]);
    $accounts = [];
    foreach ($input['accounts'] as $code => $details) {
        $accounts[$code] = Account::factory()->create([
            'team_id' => $team->id, 'user_id' => $owner->id, 'currency_id' => $currency->getKey(),
            'account_number' => (string) $code, 'account_name' => $details['name'],
            'account_type' => $details['type'], 'normal_balance' => $details['normal_balance'],
            'opening_balance' => 0, 'balance' => 0,
        ]);
    }

    $stock = InventoryItem::factory()->create([
        'team_id' => $team->id, 'account_id' => $accounts[1200]->id, 'sku' => 'GLASS-FIXTURE',
        'current_quantity' => 0, 'average_cost' => 0, 'valuation_method' => 'fifo', 'is_active' => true,
    ]);
    $moves = app(InventoryMovementService::class);
    $inventory = $input['inventory'];
    foreach ($input['journals'] as $record) {
        $this->travelTo(Carbon::parse($record['date'].' 12:00:00'));
        if ($record['reference'] === 'GLASS-DEMO-03') {
            $layer = $moves->recordPurchase($stock, $inventory['units_received'], (float) $inventory['unit_cost']);
            expect((int) $layer->quantity)->toBe($inventory['units_received']);
        }
        if ($record['reference'] === 'GLASS-DEMO-07') {
            $sale = $moves->recordSale($stock, $inventory['units_used'], $accounts[5000]);
            expect($sale['cogs'])->toBe(24000.00)
                ->and($sale['journal_entry']->fresh()->is_posted)->toBeFalse();
            $sale['journal_entry']->post();

            continue;
        }
        $journal = JournalEntry::factory()->create([
            'team_id' => $team->id, 'user_id' => $owner->id, 'entry_date' => $record['date'], 'entry_type' => 'general',
            'reference_number' => $record['reference'], 'memo' => $record['description'],
            'cash_flow_activity' => $record['cash_flow_activity'],
        ]);
        foreach ($record['lines'] as $line) {
            $journal->lines()->create(['account_id' => $accounts[$line['account']]->id,
                'debit_amount' => $line['debit'], 'credit_amount' => $line['credit']]);
        }
        $journal->post();
    }
    $this->travelBack();

    expect((int) $stock->fresh()->current_quantity)->toBe($inventory['closing_units'])
        ->and(number_format((float) app(InventoryService::class)->getInventoryValue(), 2, '.', ''))->toBe($inventory['closing_value']);
    $end = Carbon::parse($input['period_end']);
    $start = Carbon::parse($input['period_start']);
    $trial = app(GeneralLedgerService::class)->getTrialBalance($end, $currency)->keyBy('account_id');
    foreach ($input['expected_trial_balance'] as $code => $expected) {
        $actual = $trial[$accounts[$code]->id];
        expect([$actual['debit'], $actual['credit']])->toBe([$expected['debit'], $expected['credit']]);
    }
    $statements = app(FinancialStatementService::class)->withTeam($team->id);
    $bs = $statements->balanceSheet($end);
    $pl = $statements->profitAndLoss($start, $end);
    $cf = $statements->cashFlowStatement($start, $end);
    $expected = $input['expected'];
    expect($bs['assets']['total'])->toBe($expected['assets'])
        ->and($bs['total_liabilities_and_equity'])->toBe($expected['assets'])
        ->and($pl['net_income'])->toBe($expected['profit'])
        ->and($cf['beginning_cash'])->toBe($expected['opening_cash'])
        ->and($cf['ending_cash'])->toBe($expected['closing_cash'])
        ->and($cf['operating_activities']['net_cash_from_operations'])->toBe($expected['operating_cash'])
        ->and($cf['investing_activities']['net_cash_from_investing'])->toBe($expected['investing_cash'])
        ->and($cf['financing_activities']['net_cash_from_financing'])->toBe($expected['financing_cash'])
        ->and($cf['classification_complete'])->toBeTrue();

    $credits = $debits = '0.00';
    $csv = tempnam(sys_get_temp_dir(), 'glass-fixture-');
    try {
        $content = "Date,Description,Amount\n";
        foreach ($input['sample_bank_rows'] as $row) {
            $content .= implode(',', [$row['date'], $row['reference'], $row['amount']])."\n";
            if (bccomp($row['amount'], '0.00', 2) > 0) {
                $credits = bcadd($credits, $row['amount'], 2);
            } else {
                $debits = bcsub($debits, $row['amount'], 2);
            }
        }
        file_put_contents($csv, $content);
        $statement = BankStatement::query()->create([
            'team_id' => $team->id, 'account_id' => $accounts[1000]->id, 'statement_date' => $end->toDateString(),
            'total_credits' => $credits, 'total_debits' => $debits, 'ending_balance' => $expected['closing_cash'],
            'reconciled' => false,
        ]);
        $importer = app(BankStatementImportService::class);
        expect($importer->importFromCsv($csv, $statement))->toHaveCount(count($input['sample_bank_rows']))
            ->and($importer->importFromCsv($csv, $statement))->toHaveCount(0);
        $review = app(BankLedgerReconciliation::class)->review($statement->getKey());
        expect($review['matches'])->toHaveCount(9)
            ->and($review['balanced'])->toBeTrue()
            ->and($review['residual_variance'])->toBe('0.00')
            ->and($statement->fresh()->reconciled)->toBeFalse();
    } finally {
        unlink($csv);
    }
    Http::assertNothingSent();
});

<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\TeamManagementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncomeStatementPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_opposite_normal_accounts_reduce_income_statement_totals_and_retained_earnings(): void
    {
        $owner = User::factory()->create();
        $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $this->actingAs($owner->fresh());

        $account = fn (string $type, string $side): Account => Account::factory()->create([
            'team_id' => $team->getKey(),
            'user_id' => $owner->getKey(),
            'account_type' => $type,
            'normal_balance' => $side,
            'opening_balance' => 0,
            'balance' => 0,
        ]);
        $cash = $account('cash', 'debit');
        $sales = $account('revenue', 'credit');
        $salesReturns = $account('revenue', 'debit');
        $costOfSales = $account('cost_of_goods_sold', 'debit');
        $costReduction = $account('cost_of_goods_sold', 'credit');
        $expense = $account('expense', 'debit');
        $expenseRecovery = $account('expense', 'credit');

        foreach ([
            [$cash, $sales, 1000],
            [$salesReturns, $cash, 100],
            [$costOfSales, $cash, 400],
            [$cash, $costReduction, 40],
            [$expense, $cash, 200],
            [$cash, $expenseRecovery, 20],
        ] as [$debit, $credit, $amount]) {
            $journal = JournalEntry::factory()->create([
                'entry_date' => '2026-02-20',
                'entry_type' => 'general',
                'team_id' => $team->getKey(),
                'user_id' => $owner->getKey(),
            ]);
            $journal->lines()->create(['account_id' => $debit->getKey(), 'debit_amount' => $amount, 'credit_amount' => 0]);
            $journal->lines()->create(['account_id' => $credit->getKey(), 'debit_amount' => 0, 'credit_amount' => $amount]);
            $journal->post();
        }

        $date = Carbon::parse('2026-02-28');
        $service = app(FinancialStatementService::class);
        $pnl = $service->profitAndLoss($date->copy()->startOfMonth(), $date);
        $this->assertSame('-100.00', $pnl['revenue']['accounts']->keyBy('id')[$salesReturns->getKey()]['balance']);
        $this->assertSame('-40.00', $pnl['cost_of_goods_sold']['accounts']->keyBy('id')[$costReduction->getKey()]['balance']);
        $this->assertSame('-20.00', $pnl['expenses']['accounts']->keyBy('id')[$expenseRecovery->getKey()]['balance']);
        $this->assertSame('900.00', $pnl['revenue']['total']);
        $this->assertSame('360.00', $pnl['cost_of_goods_sold']['total']);
        $this->assertSame('540.00', $pnl['gross_profit']);
        $this->assertSame('180.00', $pnl['expenses']['total']);
        $this->assertSame('360.00', $pnl['net_income']);

        $sheet = $service->balanceSheet($date);
        $this->assertSame('360.00', $sheet['assets']['total']);
        $this->assertSame('360.00', $sheet['equity']['retained_earnings']);
        $this->assertSame('360.00', $sheet['total_liabilities_and_equity']);

        $trial = app(GeneralLedgerService::class)->getTrialBalance($date)->keyBy('account_id');
        $this->assertSame('100.00', $trial[$salesReturns->getKey()]['debit']);
        $this->assertSame('40.00', $trial[$costReduction->getKey()]['credit']);
        $this->assertSame('20.00', $trial[$expenseRecovery->getKey()]['credit']);
    }
}

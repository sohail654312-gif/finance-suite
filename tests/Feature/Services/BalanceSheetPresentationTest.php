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

class BalanceSheetPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_contra_accounts_reduce_their_balance_sheet_sections_without_changing_ledger_balances(): void
    {
        $owner = User::factory()->create();
        $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $this->actingAs($owner->fresh());

        $account = fn (string $type, string $side, int $opening = 0): Account => Account::factory()->create([
            'team_id' => $team->getKey(),
            'user_id' => $owner->getKey(),
            'account_type' => $type,
            'normal_balance' => $side,
            'opening_balance' => $opening,
            'balance' => $opening,
        ]);
        $equipment = $account('fixed_asset', 'debit', 1000);
        $cash = $account('cash', 'debit', 500);
        $loan = $account('long_term_liability', 'credit', 300);
        $capital = $account('equity', 'credit', 1200);
        $accumulatedDepreciation = $account('fixed_asset', 'credit');
        $depreciationExpense = $account('expense', 'debit');
        $loanDiscount = $account('long_term_liability', 'debit');
        $ownerDraw = $account('equity', 'debit');

        foreach ([
            [$depreciationExpense, $accumulatedDepreciation, 125],
            [$loanDiscount, $cash, 20],
            [$ownerDraw, $cash, 50],
        ] as [$debit, $credit, $amount]) {
            $journal = JournalEntry::factory()->create([
                'entry_date' => '2026-01-20',
                'entry_type' => 'general',
                'team_id' => $team->getKey(),
                'user_id' => $owner->getKey(),
            ]);
            $journal->lines()->create(['account_id' => $debit->getKey(), 'debit_amount' => $amount, 'credit_amount' => 0]);
            $journal->lines()->create(['account_id' => $credit->getKey(), 'debit_amount' => 0, 'credit_amount' => $amount]);
            $journal->post();
        }

        $date = Carbon::parse('2026-01-31');
        $service = app(FinancialStatementService::class);
        $statement = $service->balanceSheet($date);
        $assets = $statement['assets']['accounts']->keyBy('id');
        $liabilities = $statement['liabilities']['accounts']->keyBy('id');
        $equity = $statement['equity']['accounts']->keyBy('id');

        $this->assertSame('-125.00', $assets[$accumulatedDepreciation->getKey()]['balance']);
        $this->assertSame('1000.00', $assets[$equipment->getKey()]['balance']);
        $this->assertSame('430.00', $assets[$cash->getKey()]['balance']);
        $this->assertSame('-20.00', $liabilities[$loanDiscount->getKey()]['balance']);
        $this->assertSame('300.00', $liabilities[$loan->getKey()]['balance']);
        $this->assertSame('-50.00', $equity[$ownerDraw->getKey()]['balance']);
        $this->assertSame('1200.00', $equity[$capital->getKey()]['balance']);
        $this->assertSame('1305.00', $statement['assets']['total']);
        $this->assertSame('280.00', $statement['liabilities']['total']);
        $this->assertSame('1025.00', $statement['equity']['total']);
        $this->assertSame('1305.00', $statement['total_liabilities_and_equity']);
        $this->assertSame('-125.00', $service->profitAndLoss($date->copy()->startOfMonth(), $date)['net_income']);

        $trial = app(GeneralLedgerService::class)->getTrialBalance($date)->keyBy('account_id');
        $this->assertSame('125.00', $trial[$accumulatedDepreciation->getKey()]['credit']);
        $this->assertSame('20.00', $trial[$loanDiscount->getKey()]['debit']);
        $this->assertSame('50.00', $trial[$ownerDraw->getKey()]['debit']);
        $this->assertSame('credit', $accumulatedDepreciation->fresh()->normal_balance);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Account;
use App\Models\BankStatement;
use App\Models\ReconciliationRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ReconciliationService;
use App\Services\TeamManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_rule_auto_assigns_account_and_reconciles_matching_transaction(): void
    {
        $bankAccount = Account::factory()->create();
        $expenseAccount = Account::factory()->create();

        $bankStatement = BankStatement::factory()->create([
            'account_id' => $bankAccount->id,
            'statement_date' => now(),
            'total_credits' => 5000,
            'total_debits' => 0,
            'ending_balance' => 5000,
        ]);

        $matching = Transaction::factory()->create([
            'account_id' => $bankAccount->id,
            'bank_statement_id' => $bankStatement->id,
            'transaction_date' => now(),
            'amount' => 5000,
            'description' => 'ACME CORP SALARY PAYMENT',
        ]);

        ReconciliationRule::factory()->create([
            'team_id' => $bankStatement->team_id,
            'name' => 'Salary',
            'match_field' => 'description',
            'match_operator' => 'contains',
            'match_value' => 'SALARY',
            'action_account_id' => $expenseAccount->id,
            'priority' => 0,
            'is_active' => true,
        ]);

        $result = (new ReconciliationService())->reconcile($bankStatement);

        $matching->refresh();
        $this->assertTrue($matching->reconciled);
        // Only a rule assigns the posting account; the heuristic never does.
        $this->assertEquals($expenseAccount->id, $matching->debit_account_id);
        $this->assertEquals(1, $result['matched_transactions']);
    }

    public function test_reference_rule_uses_the_imported_reference_not_description_and_preview_is_read_only(): void
    {
        $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
        $bankAccount = Account::factory()->create(['team_id' => $team->getKey()]);
        $expenseAccount = Account::factory()->create(['team_id' => $bankAccount->team_id]);
        $date = now()->startOfMonth()->addDays(3);
        $statement = BankStatement::factory()->create([
            'team_id' => $bankAccount->team_id, 'account_id' => $bankAccount->id,
            'statement_date' => $date, 'total_credits' => '96.53', 'total_debits' => '0.00',
            'ending_balance' => '96.53',
        ]);
        $common = ['team_id' => $statement->team_id, 'account_id' => $bankAccount->id,
            'bank_statement_id' => $statement->id, 'transaction_date' => $date, 'reconciled' => false,
            'debit_account_id' => null];
        $matching = Transaction::factory()->create($common + [
            'external_id' => 'SYNTH-REVIEW-2026', 'description' => 'Ordinary receipt', 'amount' => '42.51',
        ]);
        $descriptionOnly = Transaction::factory()->create($common + [
            'external_id' => 'SYNTH-OTHER-2026', 'description' => 'SYNTH-REVIEW-2026', 'amount' => '54.02',
        ]);
        ReconciliationRule::factory()->create([
            'team_id' => $statement->team_id, 'match_field' => 'reference', 'match_operator' => 'equals',
            'match_value' => 'SYNTH-REVIEW-2026', 'action_account_id' => $expenseAccount->id,
        ]);
        $before = [$matching->fresh()->getRawOriginal(), $descriptionOnly->fresh()->getRawOriginal(), $statement->fresh()->getRawOriginal()];
        $service = app(ReconciliationService::class);

        $this->assertSame('0.00', $service->preview($statement)['balance_discrepancy']);
        $this->assertSame($before, [$matching->fresh()->getRawOriginal(), $descriptionOnly->fresh()->getRawOriginal(), $statement->fresh()->getRawOriginal()]);

        $this->assertSame(2, $service->reconcile($statement)['matched_transactions']);
        $this->assertEquals($expenseAccount->id, $matching->fresh()->debit_account_id);
        $this->assertNull($descriptionOnly->fresh()->debit_account_id);
    }

    public function test_non_matching_transaction_falls_back_to_heuristic(): void
    {
        $bankAccount = Account::factory()->create();
        $expenseAccount = Account::factory()->create();

        $bankStatement = BankStatement::factory()->create([
            'account_id' => $bankAccount->id,
            'statement_date' => now(),
            'total_credits' => 250,
            'total_debits' => 0,
            'ending_balance' => 250,
        ]);

        $other = Transaction::factory()->create([
            'account_id' => $bankAccount->id,
            'bank_statement_id' => $bankStatement->id,
            'transaction_date' => now(),
            'amount' => 250,
            'description' => 'OFFICE RENT',
        ]);

        ReconciliationRule::factory()->create([
            'team_id' => $bankStatement->team_id,
            'match_field' => 'description',
            'match_operator' => 'contains',
            'match_value' => 'SALARY',
            'action_account_id' => $expenseAccount->id,
        ]);

        (new ReconciliationService())->reconcile($bankStatement);

        $other->refresh();
        // Heuristic self-match still reconciles it, but no rule fired so no
        // account was assigned.
        $this->assertTrue($other->reconciled);
        $this->assertNull($other->debit_account_id);
    }
}

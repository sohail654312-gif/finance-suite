<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\BankStatement;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BankStatementImportService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\SupplierPayablesDemo;

it('reports ambiguous, unmatched, and out-of-period statement evidence without guessing or clearing rows', function (): void {
    $demo = SupplierPayablesDemo::seed(openingDate: '2026-11-30');
    $teamId = $demo->workspace->getKey();
    $this->actingAs($demo->preparer);
    $cash = Account::query()->where('team_id', $teamId)->where('account_number', 1000)->sole();
    foreach (['RC-ONE', 'RC-TWO'] as $ref) {
        $journal = JournalEntry::factory()->create(['team_id' => $teamId, 'user_id' => $demo->preparer->getKey(),
            'entry_date' => '2026-12-02', 'entry_type' => 'general', 'reference_number' => $ref, 'cash_flow_activity' => 'operating']);
        $journal->lines()->createMany([
            ['account_id' => $cash->getKey(), 'debit_amount' => '20.05', 'credit_amount' => '0.00'],
            ['account_id' => $demo->expense->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '20.05'],
        ]);
        $journal->post();
    }
    $statement = BankStatement::query()->create(['team_id' => $teamId, 'account_id' => $cash->getKey(), 'statement_date' => '2026-12-15',
        'total_credits' => '27.08', 'total_debits' => '0.00', 'ending_balance' => '100027.08']);
    $path = tempnam(sys_get_temp_dir(), 'synthetic-review-');
    try {
        file_put_contents($path, "Date,Description,Amount\n2026-12-02,Unclear duplicate amount,20.05\n2026-12-03,Unmatched,7.03\n2026-12-16,Future,4.09\n2026-12-03,Malformed,seven\n2026-12-03,Subcent,0.005\n");
        $import = app(BankStatementImportService::class)->importFromCsv($path, $statement);
        expect($import->pluck('amount')->all())->toBe(['20.05', '7.03', '4.09']);
    } finally {
        unlink($path);
    }

    $before = $statement->transactions()->orderBy('transaction_id')->get()->map->getRawOriginal()->all();
    $token = $demo->reviewer->createToken('synthetic-reconciliation-review', ['general-ledger:read'])->plainTextToken;
    Auth::forgetGuards();
    $url = '/api/v1/general-ledger/bank-reconciliation/'.$statement->getKey();
    $this->withToken($token)->getJson($url)->assertOk()
        ->assertJsonPath('balanced', false)->assertJsonPath('cleared_movement', '0.00')
        ->assertJsonCount(0, 'matches')->assertJsonCount(1, 'ambiguous')
        ->assertJsonCount(2, 'ambiguous.0.ledger')->assertJsonPath('ambiguous.0.statement.0.amount', '20.05')
        ->assertJsonPath('unmatched_statement.0.amount', '7.03')->assertJsonPath('residual_variance', '13.02')
        ->assertJsonPath('out_of_period_statement_ids', [$import->last()->getKey()])
        ->assertJsonPath('statement_credit_variance', '0.00');

    $statement->update(['total_credits' => '28.08', 'ending_balance' => '100027.08']);
    $this->getJson($url)->assertOk()->assertJsonPath('statement_credit_variance', '-1.00')->assertJsonPath('opening_variance', '1.00');
    $demo->workspace->users()->detach($demo->reviewer);
    $this->getJson($url)->assertForbidden();
    expect($statement->transactions()->orderBy('transaction_id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($statement->fresh()->reconciled)->toBeFalse();
});

it('requires authoritative account currency, stated currency agreement and a posted opening basis', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner);
    $account = Account::query()->create(['team_id' => $team->getKey(), 'account_number' => 1101, 'account_name' => 'Synthetic Bank',
        'account_type' => 'bank', 'normal_balance' => 'debit', 'user_id' => $owner->getKey()]);
    $statement = BankStatement::factory()->create(['team_id' => $team->getKey(), 'account_id' => $account->getKey(), 'reconciled' => false,
        'statement_date' => '2026-12-20', 'total_credits' => '25.05', 'total_debits' => '0.00', 'ending_balance' => '25.05']);
    $url = '/api/v1/general-ledger/bank-reconciliation/'.$statement->getKey();
    $token = $owner->createToken('synthetic-review', ['general-ledger:read'])->plainTextToken;
    Auth::forgetGuards();
    $this->withToken($token)->getJson($url)->assertUnprocessable();
    $pkr = Currency::query()->create(['name' => 'Pakistani Rupee', 'code' => 'PKR', 'symbol' => 'Rs']);
    $other = Currency::query()->create(['name' => 'Japanese Yen', 'code' => 'JPY', 'symbol' => '¥']);
    $account->update(['currency_id' => $pkr->getKey(), 'opening_balance' => '10.00']);
    $this->getJson($url)->assertUnprocessable();
    $account->update(['opening_balance' => '0.00']);

    DB::table('transactions')->insert(['account_id' => $account->getKey(), 'bank_statement_id' => $statement->getKey(),
        'team_id' => $team->getKey(), 'transaction_date' => '2026-12-10', 'amount' => '25.05', 'currency_id' => $other->getKey()]);
    $this->getJson($url)->assertUnprocessable()->assertJsonPath('message', 'The statement contains a different currency from the cash account.');
    expect($statement->fresh()->reconciled)->toBeFalse()->and(JournalEntry::count())->toBe(0);
});

<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Laravel\Sanctum\Sanctum;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Liberu\Accounting\Periods\Actions\CreatePeriod;

it('posts a typed PKR prepayment as a balance-sheet movement without recognizing an expense', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    Sanctum::actingAs($owner->fresh(), ['accounting.general-ledger.write', 'accounting.general-ledger.read', 'accounting.financial-statements.read']);
    $entity = LegalEntity::create(['team_id' => $team->getKey(), 'name' => 'Synthetic PKR prepayment',
        'currency_code' => 'PKR', 'accounting_basis' => 'accrual']);
    $book = Book::create(['legal_entity_id' => $entity->getKey(), 'name' => 'Prepayment PKR', 'code' => 'RCPRE', 'accounting_basis' => 'accrual']);
    app(CreatePeriod::class)->handle(['book_id' => $book->getKey(), 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
    $account = fn (string $code, string $name, string $type, string $normal): int => Account::create([
        'legal_entity_id' => $entity->getKey(), 'code' => $code, 'name' => $name, 'type' => $type, 'normal_balance' => $normal,
    ])->getKey();
    $cash = $account('1000', 'Cash', 'asset', 'debit');
    $prepaid = $account('1300', 'Prepaid services', 'asset', 'debit');
    $capital = $account('3000', 'Capital', 'equity', 'credit');
    $root = '/api/v1/accounting/general-ledger';
    $draft = ['book_id' => $book->getKey(), 'entry_date' => '2026-12-01'];
    $opening = $this->postJson($root, $draft + ['lines' => [
        ['account_id' => $cash, 'debit' => '500.00'], ['account_id' => $capital, 'credit' => '500.00'],
    ]])->assertCreated()->json('data.id');
    $this->postJson($root.'/'.$opening.'/post')->assertOk();

    $reference = ['source_type' => 'synthetic-service-evidence', 'source_id' => 'RC-PREPAYMENT'];
    $id = $this->postJson($root.'/prepayments', $reference + [
        'book_id' => $book->getKey(), 'entry_date' => '2026-12-10', 'lines' => [
            ['account_id' => $prepaid, 'debit' => '75.09'], ['account_id' => $cash, 'credit' => '75.09'],
        ],
    ])->assertCreated()->assertJsonPath('data.attributes.journal_type', 'prepayment')->json('data.id');
    $balances = fn (string $date): array => array_column($this->getJson($root.'/balances?book_id='.$book->getKey().'&through='.$date)
        ->assertOk()->json('data'), 'balance', 'account_id');
    expect($balances('2026-12-10')[$cash])->toBe('500.00');
    $this->postJson($root.'/'.$id.'/post')->assertOk();
    $cutoff = $balances('2026-12-31');
    $journal = JournalEntry::findOrFail($id);
    expect($cutoff[$prepaid])->toBe('75.09')->and($cutoff[$cash])->toBe('424.91')
        ->and($cutoff[$capital])->toBe('-500.00')->and($journal->isBalanced())->toBeTrue()
        ->and($journal->source_id)->toBe($reference['source_id'])
        ->and($journal->posted_by)->toBe((string) $owner->getKey());
    $this->postJson($root.'/'.$id.'/post')->assertUnprocessable();
    expect($balances('2026-12-31'))->toBe($cutoff);
    $this->getJson('/api/v1/accounting/financial-statements/profit-and-loss?book_id='.$book->getKey().'&start_date=2026-12-01&end_date=2026-12-31')
        ->assertOk()->assertJsonPath('data.expenses.total', 0)->assertJsonPath('data.net_income', 0);
    $this->getJson('/api/v1/accounting/financial-statements/balance-sheet?book_id='.$book->getKey().'&as_of_date=2026-12-31')
        ->assertOk()->assertJsonPath('data.assets.total', 500)->assertJsonPath('data.balance_check', 0);
});

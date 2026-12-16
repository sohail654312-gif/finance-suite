<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankStatements\Pages\ListBankStatements;
use App\Models\Account;
use App\Models\BankStatement;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BankStatementImportService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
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
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($demo->workspace);
    $preview = TestAction::make('reviewPostedLedger')->table($statement);
    Livewire::test(ListBankStatements::class)->assertActionVisible($preview)->mountAction($preview)
        ->assertMountedActionModalSee('Read-only review')
        ->assertMountedActionModalSee('Items or differences still need review.')
        ->assertMountedActionModalSee('Unexplained closing difference')
        ->assertMountedActionModalSee('13.02')
        ->assertMountedActionModalSee('1 bank rows and 2 ledger lines')
        ->assertMountedActionModalSee('Outside period: bank row #'.$import->last()->getKey());
    expect($statement->transactions()->orderBy('transaction_id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($statement->fresh()->reconciled)->toBeFalse();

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
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $owner->refresh();
    Livewire::test(ListBankStatements::class)->mountAction(TestAction::make('reviewPostedLedger')->table($statement))
        ->assertMountedActionModalSee('Review unavailable')
        ->assertMountedActionModalDontSee('Posted ledger closing');

    $viewer = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer);
    Livewire::test(ListBankStatements::class)->assertActionHidden(TestAction::make('reviewPostedLedger')->table($statement));
    $this->actingAs($owner);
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

it('ties imported bank closing to posted cash as of cutoff without clearing bank rows', function (): void {
    $demo = SupplierPayablesDemo::seed(openingDate: '2026-11-30');
    $teamId = $demo->workspace->getKey();
    $this->actingAs($demo->preparer);
    $cash = Account::query()->where('team_id', $teamId)->where('account_number', 1000)->sole();
    $offset = Account::query()->where('team_id', $teamId)->where('account_number', 3000)->sole();
    $journal = function (string $date, string $reference, string $amount, bool $deposit = false, bool $post = true) use ($demo, $teamId, $cash, $offset): JournalEntry {
        $entry = JournalEntry::factory()->create([
            'team_id' => $teamId, 'user_id' => $demo->preparer->getKey(),
            'entry_date' => $date, 'entry_type' => 'general', 'reference_number' => $reference,
            'cash_flow_activity' => 'financing', 'is_posted' => false,
        ]);
        $entry->lines()->createMany([
            ['account_id' => $cash->getKey(), 'debit_amount' => $deposit ? $amount : '0.00', 'credit_amount' => $deposit ? '0.00' : $amount],
            ['account_id' => $offset->getKey(), 'debit_amount' => $deposit ? '0.00' : $amount, 'credit_amount' => $deposit ? $amount : '0.00'],
        ]);
        if ($post) {
            $entry->post();
        }

        return $entry;
    };
    $deposit = $journal('2026-12-08', 'SYN-DEPOSIT', '25.09', deposit: true);
    $pendingBank = $journal('2026-12-12', 'SYN-NOT-ON-STATEMENT', '3.11');
    $journal('2026-12-16', 'SYN-AFTER-CUTOFF', '51.13', deposit: true);
    $draft = $journal('2026-12-15', 'SYN-DRAFT-WITHDRAWAL', '8.27', post: false);

    $statement = BankStatement::query()->create([
        'team_id' => $teamId, 'account_id' => $cash->getKey(), 'statement_date' => '2026-12-15',
        'total_credits' => '25.09', 'total_debits' => '8.27', 'ending_balance' => '100016.82',
    ]);
    $csv = tempnam(sys_get_temp_dir(), 'bank-cutoff-test-');
    try {
        file_put_contents($csv, "Date,Description,Amount\n2026-12-08,Synthetic deposit,25.09\n2026-12-15,Synthetic withdrawal,-8.27\n");
        $importer = app(BankStatementImportService::class);
        expect($importer->importFromCsv($csv, $statement)->pluck('amount')->all())->toBe(['25.09', '-8.27'])
            ->and($importer->importFromCsv($csv, $statement))->toHaveCount(0);
    } finally {
        unlink($csv);
    }
    $beforeStatement = $statement->fresh()->getRawOriginal();
    $readRows = fn () => $statement->transactions()->orderBy('transaction_id')->get()->map->getRawOriginal()->all();
    $beforeRows = $readRows();
    $token = $demo->reviewer->createToken('synthetic-bank-cutoff-review', ['general-ledger:read'])->plainTextToken;
    Auth::forgetGuards();
    $url = '/api/v1/general-ledger/bank-reconciliation/'.$statement->getKey();

    $this->withToken($token)->getJson($url)->assertOk()
        ->assertJsonPath('currency', 'PKR')
        ->assertJsonPath('period', ['start' => '2026-12-01', 'end' => '2026-12-15'])
        ->assertJsonPath('statement.opening_implied_by_statement', '100000.00')
        ->assertJsonPath('statement.debits', '8.27')
        ->assertJsonPath('statement.closing', '100016.82')
        ->assertJsonPath('ledger.opening_posted', '100000.00')
        ->assertJsonPath('ledger.closing', '100021.98')
        ->assertJsonPath('cleared_movement', '25.09')
        ->assertJsonPath('uncleared_movement', '-3.11')
        ->assertJsonPath('residual_variance', '8.27')
        ->assertJsonPath('balanced', false)
        ->assertJsonCount(1, 'matches')
        ->assertJsonPath('matches.0.ledger.journal_id', $deposit->getKey())
        ->assertJsonCount(1, 'unmatched_statement')
        ->assertJsonPath('unmatched_statement.0.amount', '-8.27')
        ->assertJsonCount(1, 'uncleared_ledger')
        ->assertJsonPath('uncleared_ledger.0.journal_id', $pendingBank->getKey());

    // A separate, explicit fixture action changes the source ledger; review never posts or clears anything.
    $this->actingAs($demo->preparer);
    $draft->post();
    Auth::forgetGuards();

    $journalCount = JournalEntry::query()->count();
    $after = $this->withToken($token)->getJson($url)->assertOk()
        ->assertJsonPath('ledger.movement', '13.71')
        ->assertJsonPath('ledger.closing', '100013.71')
        ->assertJsonPath('cleared_movement', '16.82')
        ->assertJsonPath('uncleared_movement', '-3.11')
        ->assertJsonPath('residual_variance', '0.00')
        ->assertJsonPath('balanced', true)
        ->assertJsonCount(2, 'matches')
        ->assertJsonPath('matches.1.ledger.journal_id', $draft->getKey())
        ->assertJsonCount(0, 'unmatched_statement')
        ->assertJsonCount(1, 'uncleared_ledger')
        ->json();

    $this->getJson($url)->assertOk()->assertExactJson($after);
    expect($statement->fresh()->getRawOriginal())->toBe($beforeStatement)
        ->and($readRows())->toBe($beforeRows)
        ->and(JournalEntry::query()->count())->toBe($journalCount);
});

it('shows bank totals in the linked account currency without assuming USD', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $pkr = Currency::query()->create(['code' => 'PKR', 'name' => 'Pakistani Rupee', 'symbol' => 'Rs']);
    $eur = Currency::query()->create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€']);
    foreach ([[$pkr->getKey(), '108.33'], [$eur->getKey(), '46.07'], [null, '19.29']] as $index => [$currencyId, $balance]) {
        $account = Account::query()->create([
            'team_id' => $team->getKey(), 'account_number' => 1105 + $index, 'account_name' => 'Synthetic statement account '.$index,
            'account_type' => 'bank', 'normal_balance' => 'debit', 'user_id' => $owner->getKey(), 'currency_id' => $currencyId,
        ]);
        BankStatement::query()->create([
            'team_id' => $team->getKey(), 'account_id' => $account->getKey(), 'statement_date' => '2026-12-18',
            'total_credits' => $balance, 'total_debits' => '0.00', 'ending_balance' => $balance,
        ]);
    }

    Livewire::test(ListBankStatements::class)
        ->assertSee('PKR 108.33')->assertSee('EUR 46.07')->assertSee('19.29 (currency unknown)')
        ->assertDontSee('$108.33')->assertDontSee('$46.07')->assertDontSee('$19.29');
});

it('discloses other statements in the same workspace, account and month without changing balances or sign-off', function (): void {
    $demo = SupplierPayablesDemo::seed(openingDate: '2026-11-30');
    $team = $demo->workspace;
    $this->actingAs($demo->preparer);
    $cash = Account::query()->where('team_id', $team->id)->where('account_number', 1000)->sole();
    $otherCash = Account::factory()->create(['team_id' => $team->id, 'account_type' => 'bank', 'normal_balance' => 'debit']);
    $create = fn (string $date, Account $account): BankStatement => BankStatement::query()->create([
        'team_id' => $team->id, 'account_id' => $account->getKey(), 'statement_date' => $date,
        'total_credits' => 0, 'total_debits' => 0, 'ending_balance' => '100000.00', 'reconciled' => false,
    ]);
    $statement = $create('2026-12-20', $cash);
    $create('2026-12-10', $cash);
    $create('2026-12-31', $cash);
    $create('2026-12-10', $otherCash);
    $create('2027-01-01', $cash);

    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    Livewire::test(ListBankStatements::class)
        ->mountAction(TestAction::make('reviewPostedLedger')->table($statement))
        ->assertMountedActionModalSee('Balances agree after known uncleared movement.')
        ->assertMountedActionModalSee('Check date coverage and duplicate imports before signing off.');

    $token = $demo->reviewer->createToken('synthetic-overlap-review', ['general-ledger:read'])->plainTextToken;
    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/v1/general-ledger/bank-reconciliation/'.$statement->getKey())->assertOk()
        ->assertJsonPath('same_account_month_statement_count', 2)
        ->assertJsonPath('residual_variance', '0.00')
        ->assertJsonPath('balanced', true);
    expect($statement->fresh()->reconciled)->toBeFalse()->and($statement->transactions()->count())->toBe(0);
});

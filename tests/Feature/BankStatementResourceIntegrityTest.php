<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankStatements\BankStatementResource;
use App\Filament\App\Resources\BankStatements\Pages\CreateBankStatement;
use App\Filament\App\Resources\BankStatements\Pages\ListBankStatements;
use App\Models\Account;
use App\Models\BankStatement;
use App\Models\ReconciliationRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankStatementImportService;
use App\Services\ReconciliationService;
use App\Services\TeamManagementService;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('lists and creates statements in the real app panel without an injected Filament tenant', function (): void {
    $teams = app(TeamManagementService::class);
    $owner = User::factory()->create();
    $team = $teams->createPersonalTeamForUser($owner);
    $foreignTeam = $teams->createPersonalTeamForUser(User::factory()->create());
    $account = Account::factory()->create(['team_id' => $team->getKey()]);
    $foreignAccount = Account::factory()->create(['team_id' => $foreignTeam->getKey()]);
    $statement = BankStatement::factory()->create(['team_id' => $team->getKey(), 'account_id' => $account->getKey(), 'statement_date' => '2026-10-01']);
    $foreignStatement = BankStatement::factory()->create(['team_id' => $foreignTeam->getKey(), 'account_id' => $foreignAccount->getKey()]);

    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    Livewire::test(ListBankStatements::class)
        ->assertCanSeeTableRecords([$statement])
        ->assertCanNotSeeTableRecords([$foreignStatement])
        ->filterTable('date', ['from' => '2026-10-02', 'until' => '2026-10-31'])
        ->assertCanNotSeeTableRecords([$statement]);

    $form = ['statement_date' => '2026-11-01', 'total_credits' => '25.00', 'total_debits' => '5.00', 'ending_balance' => '20.00'];
    Livewire::test(CreateBankStatement::class)
        ->fillForm($form + ['account_id' => $foreignAccount->getKey()])
        ->call('create')->assertHasFormErrors(['account_id']);
    $this->assertDatabaseCount('bank_statements', 2);

    Livewire::test(CreateBankStatement::class)
        ->fillForm($form + ['account_id' => $account->getKey()])
        ->call('create')->assertHasNoFormErrors();
    $this->assertDatabaseHas('bank_statements', ['team_id' => $team->getKey(), 'account_id' => $account->getKey(), 'ending_balance' => '20.00']);
    expect(BankStatementResource::canCreate())->toBeTrue()
        ->and(BankStatementResource::canEdit($statement))->toBeTrue()
        ->and(BankStatementResource::canDelete($statement))->toBeTrue()
        ->and(BankStatementResource::canDeleteAny())->toBeTrue()
        ->and(BankStatementResource::canEdit($foreignStatement))->toBeFalse()
        ->and(BankStatementResource::canDelete($foreignStatement))->toBeFalse();

    // A conflicting route context is never a fallback to a different workspace.
    Filament::setTenant($foreignTeam, isQuiet: true);
    expect(BankStatementResource::workspaceId())->toBeNull()
        ->and(BankStatementResource::workspaceId(write: true))->toBeNull();
    Filament::setTenant(null, isQuiet: true);
    $viewer = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());
    expect(BankStatementResource::canCreate())->toBeFalse()
        ->and(BankStatementResource::canEdit($statement))->toBeFalse()
        ->and(BankStatementResource::canDelete($statement))->toBeFalse()
        ->and(BankStatementResource::canDeleteAny())->toBeFalse();
    Livewire::test(ListBankStatements::class)->assertCanSeeTableRecords([$statement])
        ->assertCanNotSeeTableRecords([$foreignStatement])
        ->assertActionDisabled(TestAction::make('import')->table($statement));
});

it('does not reconcile a foreign transaction even when it references the same account and statement', function (): void {
    $teams = app(TeamManagementService::class);
    $team = $teams->createPersonalTeamForUser(User::factory()->create());
    $foreignTeam = $teams->createPersonalTeamForUser(User::factory()->create());
    $account = Account::factory()->create(['team_id' => $team->getKey()]);
    $statement = BankStatement::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $account->getKey(),
        'statement_date' => '2026-11-01', 'total_credits' => '10.00', 'total_debits' => '0.00',
    ]);
    $fields = ['account_id' => $account->getKey(), 'bank_statement_id' => $statement->getKey(),
        'transaction_date' => '2026-11-02', 'amount' => '10.00', 'reconciled' => false];
    $mine = Transaction::factory()->create($fields + ['team_id' => $team->getKey()]);
    $foreign = Transaction::factory()->create($fields + ['team_id' => $foreignTeam->getKey()]);

    $result = app(ReconciliationService::class)->reconcileStatement($statement);
    expect($result['matched_transactions'])->toBe(1)
        ->and($result['reconciled'])->toBeTrue()
        ->and($mine->fresh()->reconciled)->toBeTrue()
        ->and($foreign->fresh()->reconciled)->toBeFalse();
});

it('previews reconciled matches without altering their account or reconciliation status', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $bank = Account::factory()->create(['team_id' => $team->getKey()]);
    $category = Account::factory()->create(['team_id' => $team->getKey()]);
    $statement = BankStatement::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $bank->getKey(),
        'statement_date' => '2026-11-01', 'total_credits' => '10.00', 'total_debits' => '0.00',
    ]);
    $transaction = Transaction::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $bank->getKey(), 'bank_statement_id' => $statement->getKey(),
        'transaction_date' => '2026-11-02', 'description' => 'Supplier refund', 'amount' => '10.00',
        'debit_account_id' => null, 'reconciled' => false,
    ]);
    ReconciliationRule::create([
        'team_id' => $team->getKey(), 'name' => 'Refund', 'match_field' => 'description',
        'match_operator' => 'contains', 'match_value' => 'refund', 'action_account_id' => $category->getKey(),
        'priority' => 1, 'is_active' => true,
    ]);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);

    $preview = TestAction::make('view_discrepancies')->table($statement);
    Livewire::test(ListBankStatements::class)
        ->assertActionVisible($preview)
        ->assertActionExists($preview, function (Action $action): bool {
            $content = $action->getModalContent();
            expect($content)->toBeInstanceOf(View::class);
            expect($content->getData()['result']['matched_transactions'])->toBe(1);

            return true;
        });
    expect($transaction->fresh()->reconciled)->toBeFalse()
        ->and($transaction->fresh()->debit_account_id)->toBeNull()
        ->and($statement->fresh()->reconciled)->toBeFalse();

    Livewire::test(ListBankStatements::class)
        ->callAction(TestAction::make('reconcile')->table($statement))
        ->assertHasNoActionErrors();
    expect($transaction->fresh()->reconciled)->toBeTrue()
        ->and($transaction->fresh()->debit_account_id)->toBe($category->getKey())
        ->and($statement->fresh()->reconciled)->toBeTrue();
});

it('retains statement ownership on an import without an authenticated session', function (): void {
    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $account = Account::factory()->create(['team_id' => $team->getKey()]);
    $statement = BankStatement::factory()->create(['team_id' => $team->getKey(), 'account_id' => $account->getKey()]);
    $disk = Storage::fake('local');
    $disk->put('statement.csv', "Date,Description,Amount\n2026-11-02,Refund,10.00\n");

    $transaction = app(BankStatementImportService::class)->importFromCsv($disk->path('statement.csv'), $statement)->sole()->fresh();
    expect($transaction->team_id)->toBe($team->getKey())
        ->and($transaction->bank_statement_id)->toBe($statement->getKey())
        ->and($transaction->reconciled)->toBeFalse();
});

it('preserves equal legitimate CSV rows and makes a byte-identical statement upload safe to retry', function (): void {
    $teams = app(TeamManagementService::class);
    $owner = User::factory()->create();
    $team = $teams->createPersonalTeamForUser($owner);
    $foreign = $teams->createPersonalTeamForUser(User::factory()->create());
    $account = Account::factory()->create(['team_id' => $team->getKey()]);
    $foreignAccount = Account::factory()->create(['team_id' => $foreign->getKey()]);
    $statement = BankStatement::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $account->getKey(),
        'statement_date' => '2026-11-30', 'total_credits' => '20.02', 'total_debits' => '5.01', 'ending_balance' => '15.01',
    ]);
    $other = BankStatement::factory()->create(['team_id' => $foreign->getKey(), 'account_id' => $foreignAccount->getKey()]);
    $disk = Storage::fake('local');
    $csv = "Date,Description,Amount\n2026-11-02,Refund,10.01\n2026-11-02,Refund,10.01\n2026-11-03,Charge,-5.01\n";
    $disk->put('first.csv', $csv);
    $disk->put('retry.csv', $csv);
    $importer = app(BankStatementImportService::class);

    $first = $importer->importFromCsv($disk->path('first.csv'), $statement);
    expect($first)->toHaveCount(3)->and($first->pluck('amount')->all())->toBe(['10.01', '10.01', '-5.01']);
    expect($importer->importFromCsv($disk->path('first.csv'), $other))->toHaveCount(3);

    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    Livewire::test(ListBankStatements::class)->assertCanSeeTableRecords([$statement])
        ->assertCanNotSeeTableRecords([$other])
        ->callAction(TestAction::make('reconcile')->table($statement))->assertHasNoActionErrors();
    $before = $statement->transactions()->orderBy('transaction_id')->get()->map->getRawOriginal()->all();

    expect($importer->importFromCsv($disk->path('retry.csv'), $statement))->toBeEmpty()
        ->and($statement->transactions()->orderBy('transaction_id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($statement->fresh()->reconciled)->toBeTrue()
        ->and($other->transactions()->where('reconciled', true)->count())->toBe(0)
        ->and(app(ReconciliationService::class)->preview($statement))->toMatchArray([
            'matched_transactions' => 3, 'unmatched_transactions' => 0,
            'total_credits' => '20.02', 'total_debits' => '5.01', 'balance_discrepancy' => '0.00',
        ]);
});

it('returns a stable failure when the local statement upload file is unavailable and leaves balances intact', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $bank = Account::factory()->create(['team_id' => $team->getKey()]);
    $statement = BankStatement::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $bank->getKey(),
        'total_credits' => '28.11', 'total_debits' => '0.00', 'ending_balance' => '28.11',
    ])->refresh();
    $path = Storage::fake('local')->path('missing-synthetic.csv');
    $before = $statement->getRawOriginal();

    expect(fn () => app(BankStatementImportService::class)->importFromCsv($path, $statement))
        ->toThrow(RuntimeException::class, 'Unable to read the CSV statement.')
        ->and(Transaction::query()->count())->toBe(0)
        ->and($statement->fresh()->getRawOriginal())->toBe($before);
});

it('does not display a presumed currency when the stored bank account is not present in the statement projection', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $team->forceFill(['accounting_setup' => ['currency' => 'PKR']])->save();
    $account = Account::factory()->create(['team_id' => $team->getKey()]);
    $statement = BankStatement::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $account->getKey(), 'ending_balance' => '37.08',
        'total_credits' => '37.08', 'total_debits' => '0.00',
    ])->refresh();
    $before = $statement->getRawOriginal();
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);

    $scopes = (new Account())->getAllGlobalScopes();
    try {
        Account::addGlobalScope('synthetic-projection-unavailable', static fn ($query) => $query->whereKeyNot($account->getKey()));
        Livewire::test(ListBankStatements::class)->assertCanSeeTableRecords([$statement])
            ->assertSee('37.08 (currency unknown)')->assertDontSee('PKR 37.08');
    } finally {
        Account::setAllGlobalScopes($scopes);
    }

    expect($statement->fresh()->getRawOriginal())->toBe($before)
        ->and(Transaction::query()->count())->toBe(0);
});

it('rejects a normal unsupported statement format before writing rows and can still ingest a subsequent CSV', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $bank = Account::factory()->create(['team_id' => $team->getKey()]);
    $statement = BankStatement::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $bank->getKey(),
        'total_credits' => '28.11', 'total_debits' => '0.00', 'ending_balance' => '28.11',
    ])->refresh();
    $disk = Storage::fake('local');
    $contents = "Date,Description,Amount\n2026-12-01,Synthetic deposit,28.11\n";
    $disk->put('ordinary-export.txt', $contents);
    $disk->put('reexported.csv', $contents);
    $service = app(BankStatementImportService::class);
    $before = $statement->getRawOriginal();

    expect(fn () => $service->importUploadedStatement($disk->path('ordinary-export.txt'), $statement))
        ->toThrow(RuntimeException::class, 'Unsupported file format')
        ->and(Transaction::query()->count())->toBe(0)
        ->and($statement->fresh()->getRawOriginal())->toBe($before);
    expect($service->importUploadedStatement($disk->path('reexported.csv'), $statement)->sole()->amount)->toBe('28.11');
});

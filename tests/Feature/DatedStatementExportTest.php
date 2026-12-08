<?php

declare(strict_types=1);

use App\Filament\App\Pages\ConsolidatedReports;
use App\Filament\App\Resources\ChartOfAccounts\Pages\ListChartOfAccounts;
use App\Filament\App\Resources\Invoices\Pages\EditInvoice;
use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Filament\App\Resources\Invoices\RelationManagers\DocumentsRelationManager;
use App\Filament\App\Resources\Transactions\Pages\ListTransactions;
use App\Models\Account;
use App\Models\Currency;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Number;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Support\DatedStatementExportFixture;

function datedJournalCents(int $teamId, string $end, ?string $start = null): array
{
    return DB::table('journal_entry_lines as lines')
        ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
        ->join('accounts', 'accounts.id', '=', 'lines.account_id')
        ->where('entries.team_id', $teamId)->where('accounts.team_id', $teamId)
        ->where('entries.is_posted', true)->whereDate('entries.entry_date', '<=', $end)
        ->when($start, fn ($query) => $query->whereDate('entries.entry_date', '>=', $start))
        ->groupBy('accounts.account_number')
        ->selectRaw('accounts.account_number, sum(cast(round(lines.debit_amount * 100) as bigint) - cast(round(lines.credit_amount * 100) as bigint)) as cents')
        ->pluck('cents', 'account_number')->map(fn ($cents): int => (int) $cents)->all();
}

function statementAmount(int $cents): string
{
    return bcdiv((string) $cents, '100', 2);
}

function statementEvidenceRows(): array
{
    $keys = [
        'accounts' => 'id', 'journal_entries' => 'id', 'journal_entry_lines' => 'id',
        'invoices' => 'id', 'payments' => 'payment_id', 'bills' => 'bill_id', 'bill_payments' => 'payment_id',
        'approval_requests' => 'id', 'approval_steps' => 'id', 'audit_logs' => 'id', 'transactions' => 'transaction_id',
    ];

    return collect($keys)->map(fn (string $key, string $table): array => DB::table($table)->orderBy($key)->get()->all())->toArray();
}

it('reconciles the dated statement screen and native controls to independently summed posted lines', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-03T09:00:00Z'));
    Http::preventStrayRequests();
    Notification::fake();
    $fixture = new DatedStatementExportFixture(User::factory()->create());
    $this->actingAs($fixture->owner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    config(['app.locale' => 'en_US']);
    $eur = Currency::factory()->create(['code' => 'EUR', 'name' => 'Euro', 'is_default' => false]);
    $document = Transaction::factory()->create(['team_id' => $fixture->team->getKey(), 'account_id' => $fixture->account(1000)->getKey(),
        'transaction_date' => '2026-12-01', 'currency_id' => $eur->getKey(), 'amount' => '41.67', 'exchange_rate' => '1.234567']);
    $legacy = Transaction::factory()->create(['team_id' => $fixture->team->getKey(), 'account_id' => $fixture->account(1000)->getKey(),
        'transaction_date' => '2026-12-01', 'currency_id' => null, 'amount' => '57.32']);
    $before = json_encode(statementEvidenceRows(), JSON_THROW_ON_ERROR);
    Livewire::test(ListTransactions::class)->assertCanSeeTableRecords([$document, $legacy])
        ->assertSee(Number::currency(41.67, in: 'EUR', locale: 'en_US', precision: 2))
        ->assertSee('57.32 (currency unknown)');
    $page = Livewire::test(ConsolidatedReports::class);
    expect($fixture->rejected->approvalRequest()->sole()->status)->toBe('rejected')
        ->and($fixture->rejected->is_posted)->toBeFalse();

    Sanctum::actingAs($fixture->owner, ['general-ledger:read']);
    $endpoint = '/api/v1/general-ledger/';
    $asOfCases = [
        ['2026-11-30', '2026-11-30', 22222, 10134, 5216, 7133, 32356, 20007, 2215, 37572],
        ['2026-12-01', '2026-12-01', 22808, 7627, 3295, 0, 30435, 22222, 586, 35651],
        ['2026-11-30', '2026-12-01', 22808, 7627, 3295, 7133, 30435, 20007, 2801, 35651],
    ];
    foreach ($asOfCases as [$start, $asOf, $cash, $ar, $ap, $profit, $assets, $opening, $operation, $trialTotal]) {
        $signed = datedJournalCents($fixture->team->getKey(), $asOf);
        $movement = datedJournalCents($fixture->team->getKey(), $asOf, $start);
        $retained = -$signed[4000] - $signed[5100];
        $equity = -$signed[3000] + $retained;
        expect($signed[1000])->toBe($cash)->and($signed[1100])->toBe($ar)->and($signed[2000])->toBe(-$ap)
            ->and(-($movement[4000] ?? 0) - ($movement[5100] ?? 0))->toBe($profit)
            ->and($signed[1000] + $signed[1100])->toBe($assets)
            ->and($ap + $equity)->toBe($assets)
            ->and(array_sum($signed))->toBe(0)->and($movement[1000])->toBe($operation)
            ->and($signed[1000] - $movement[1000])->toBe($opening);

        $page->fillForm(['consolidation_group_id' => $fixture->group->getKey(), 'start_date' => $start, 'end_date' => $asOf])
            ->call('generate')->assertHasNoErrors()->assertSee('Reporting currency USD')
            ->assertSee('Profit & Loss (consolidated)')->assertSee('Balance Sheet (consolidated)')
            ->assertSee(statementAmount($assets))->assertSee(statementAmount($cash));
        $balanceSheet = $page->get('balanceSheet')['members'][0]['statement'];
        expect($page->get('profitAndLoss')['members'][0]['statement']['net_income'])->toBe(statementAmount($profit))
            ->and($balanceSheet['assets']['total'])->toBe(statementAmount($assets))
            ->and($balanceSheet['liabilities']['total'])->toBe(statementAmount($ap))
            ->and($balanceSheet['equity']['retained_earnings'])->toBe(statementAmount($retained))
            ->and($balanceSheet['equity']['total'])->toBe(statementAmount($equity))
            ->and($balanceSheet['total_liabilities_and_equity'])->toBe(statementAmount($assets))
            ->and($page->get('cashFlow')['consolidated']['beginning_cash'])->toBe(statementAmount($opening))
            ->and($page->get('cashFlow')['consolidated']['operating'])->toBe(statementAmount($operation))
            ->and($page->get('cashFlow')['consolidated']['ending_cash'])->toBe(statementAmount($cash));

        $this->getJson($endpoint.'controls?as_of='.$asOf)->assertOk()->assertJsonPath('cash_ledger_balance', statementAmount($cash))
            ->assertJsonPath('receivables.ledger_balance', statementAmount($ar))->assertJsonPath('receivables.posted_source_balance', statementAmount($ar))
            ->assertJsonPath('receivables.variance', '0.00')->assertJsonPath('payables.ledger_balance', statementAmount($ap))
            ->assertJsonPath('payables.posted_source_balance', statementAmount($ap))->assertJsonPath('payables.variance', '0.00');
        $this->getJson($endpoint.'cash-flow?start_date='.$start.'&end_date='.$asOf)->assertOk()
            ->assertJsonPath('currency', 'USD')->assertJsonPath('beginning_cash', statementAmount($opening))
            ->assertJsonPath('operating_activities.net_cash_from_operations', statementAmount($operation))
            ->assertJsonPath('ending_cash', statementAmount($cash))->assertJsonPath('reconciliation_variance', '0.00');

        $rows = collect($this->getJson($endpoint.'trial-balance?date='.$asOf)->assertOk()->json())->keyBy('account_id');
        foreach ($signed as $number => $net) {
            $row = $rows[$fixture->account((int) $number)->getKey()];
            expect($row['debit'])->toBe(statementAmount(max(0, $net)))->and($row['credit'])->toBe(statementAmount(max(0, -$net)));
        }
        expect($rows->pluck('debit')->reduce(fn (string $sum, string $amount) => bcadd($sum, $amount, 2), '0.00'))->toBe(statementAmount($trialTotal))
            ->and($rows->pluck('credit')->reduce(fn (string $sum, string $amount) => bcadd($sum, $amount, 2), '0.00'))->toBe(statementAmount($trialTotal));
    }

    $this->artisan('invoices:post', ['invoice' => $fixture->unpostedInvoice->getKey()])
        ->expectsOutput('Submit the current generated journal for review before posting.')->assertFailed();
    $posted = $fixture->invoice->fresh();
    $this->artisan('invoices:post', ['invoice' => $posted->getKey()])
        ->expectsOutput("Invoice {$posted->getKey()} already posted (entry {$posted->journal_entry_id}); skipped.")->assertSuccessful();
    expect(json_encode(statementEvidenceRows(), JSON_THROW_ON_ERROR))->toBe($before);
});

it('exports the chart opening amount and the invoice document without changing posted balances', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-03T09:00:00Z'));
    Http::preventStrayRequests();
    Notification::fake();
    $fixture = new DatedStatementExportFixture(User::factory()->create());
    $this->actingAs($fixture->owner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $ledger = fn (): string => json_encode(statementEvidenceRows(), JSON_THROW_ON_ERROR);
    $before = $ledger();

    $chart = Livewire::test(ListChartOfAccounts::class)->callAction('exportAccounts')->assertFileDownloaded('chart-of-accounts.csv');
    $download = base64_decode($chart->effects['download']['content'], true);
    $rows = collect(explode("\n", trim($download)))->map(fn (string $line): array => str_getcsv($line, escape: ''));
    expect($rows->shift())->toBe(['account_number', 'account_name', 'account_type', 'normal_balance', 'opening_balance', 'parent_number', 'description', 'is_active']);
    $cash = $fixture->account(1000);
    expect($rows->first(fn (array $row): bool => $row[0] === '1000'))
        ->toBe(['1000', $cash->account_name, 'asset', 'debit', '0.00', '', $cash->description ?? '', '1'])
        ->and($cash->balance)->toBe('239.17');
    expect($rows)->toHaveCount(Account::where('team_id', $fixture->team->getKey())->count());

    $invoice = $fixture->invoice->fresh();
    $pdf = Livewire::test(ListInvoices::class)->callAction(TestAction::make('download')->table($invoice))
        ->assertFileDownloaded('invoice_STATEMENT-SYNTHETIC-001.pdf', contentType: 'application/pdf');
    expect(base64_decode($pdf->effects['download']['content'], true))->toStartWith('%PDF-')
        ->and($invoice->total_amount)->toBe('123.49')->and($invoice->payments()->whereNotNull('journal_entry_id')->count())->toBe(2)
        ->and($invoice->journalEntry->lines()->where('account_id', $fixture->account(1100)->getKey())->sole()->debit_amount)->toBe('123.49')
        ->and($ledger())->toBe($before);

    $other = Team::forceCreate(['user_id' => $fixture->owner->getKey(), 'name' => 'Synthetic alternate chart', 'personal_team' => false]);
    Account::factory()->create(['team_id' => $other->getKey(), 'account_number' => 9811, 'account_name' => 'Alternate chart cash',
        'account_type' => 'asset', 'normal_balance' => 'debit']);
    $fixture->owner->switchTeam($other);
    Livewire::test(ListChartOfAccounts::class)->callAction('exportAccounts')->assertFileDownloaded('chart-of-accounts.csv',
        content: "account_number,account_name,account_type,normal_balance,opening_balance,parent_number,description,is_active\n"
            ."9811,\"Alternate chart cash\",asset,debit,0.00,,,1\n");
    expect($cash->fresh()->getRawOriginal())->toBe($cash->getRawOriginal());
});

it('refuses to stream an archived invoice attachment whose current version is absent', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'total_amount' => '25.37']);
    $document = Document::create([
        'documentable_type' => $invoice->getMorphClass(), 'documentable_id' => $invoice->getKey(), 'team_id' => $team->getKey(),
        'name' => 'Synthetic archived invoice.pdf', 'disk' => 'local',
    ]);
    $before = $document->fresh()->getRawOriginal();

    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => EditInvoice::class])
        ->assertCanSeeTableRecords([$document])->mountAction(TestAction::make('download')->table($document))->assertNotFound()->assertNoFileDownloaded();
    expect($document->fresh()->getRawOriginal())->toBe($before)->and($document->versions()->count())->toBe(0)
        ->and($invoice->fresh()->total_amount)->toBe('25.37')->and($invoice->fresh()->journal_entry_id)->toBeNull();
});

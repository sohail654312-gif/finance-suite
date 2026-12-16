<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankStatements\Pages\ListBankStatements;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\ImportFailedNotification;
use App\Services\BankStatementImportService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->workspace = app(TeamManagementService::class)->createPersonalTeamForUser($this->owner);
    $currency = Currency::query()->create(['name' => 'Pakistani rupee', 'code' => 'PKR', 'symbol' => 'Rs']);
    $this->account = Account::factory()->create(['team_id' => $this->workspace->getKey(), 'account_type' => 'bank',
        'normal_balance' => 'debit', 'currency_id' => $currency->getKey(), 'opening_balance' => '0.00']);
    $this->statement = BankStatement::factory()->create(['team_id' => $this->workspace->getKey(), 'account_id' => $this->account->getKey(),
        'statement_date' => '2026-11-30', 'total_credits' => '50.00', 'total_debits' => '0.00', 'ending_balance' => '50.00',
        'reconciled' => false]);
});

it('uploads synthetic CSV through the bank statement action and warns about unresolved totals', function (): void {
    $disk = Storage::fake('local');
    $this->actingAs($this->owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->workspace);
    $upload = fn () => UploadedFile::fake()->createWithContent('monthly.csv',
        "Date,Description,Amount\n2026-11-16,Synthetic receipt,25.02\n2026-11-17,Invalid quantity,not-an-amount\n2026-11-18,Subcent,0.005\n");
    $import = TestAction::make('import')->table($this->statement);

    Livewire::test(ListBankStatements::class)->callAction($import, data: ['statement_file' => $upload()])
        ->assertHasNoActionErrors()->assertNotified('CSV import needs review');
    $row = $this->statement->transactions()->sole();
    expect($row->description)->toBe('Synthetic receipt')->and($row->amount)->toBe('25.02')
        ->and($row->team_id)->toBe($this->workspace->getKey())->and($row->reconciled)->toBeFalse()
        ->and($disk->allFiles('statement-imports'))->toBe([]);

    Livewire::test(ListBankStatements::class)->callAction($import, data: ['statement_file' => $upload()])
        ->assertNotified('CSV import needs review');
    expect($this->statement->transactions()->sole()->getKey())->toBe($row->getKey());

    Livewire::test(ListBankStatements::class)->callAction(TestAction::make('reconcile')->table($this->statement))
        ->assertNotified('Reconciliation Completed with Issues');
    expect($this->statement->fresh()->reconciled)->toBeFalse()
        ->and($this->account->fresh()->balance)->toBe($this->account->balance)
        ->and(JournalEntry::count())->toBe(0);
});

it('records an in-app failure and removes a rejected upload without altering the statement or imported transactions', function (): void {
    $disk = Storage::fake('local');
    $this->owner->notificationPreference()->create([
        'mail_enabled' => false, 'database_enabled' => true, 'sms_enabled' => false,
    ]);
    $this->actingAs($this->owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->workspace);
    $row = Transaction::factory()->create([
        'team_id' => $this->workspace->getKey(), 'bank_statement_id' => $this->statement->getKey(),
        'account_id' => $this->account->getKey(), 'amount' => '17.12', 'reconciled' => false,
    ]);
    $statement = $this->statement->fresh()->getRawOriginal();
    $original = $row->fresh()->getRawOriginal();
    $audit = AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $upload = UploadedFile::fake()->createWithContent('incomplete.ofx', '<OFX><BANKMSGSRSV1>')
        ->mimeType('application/x-ofx');
    Livewire::test(ListBankStatements::class)
        ->callAction(TestAction::make('import')->table($this->statement), data: ['statement_file' => $upload])
        ->assertHasNoActionErrors()->assertNotified('Import Failed');

    $notice = $this->owner->notifications()->where('type', ImportFailedNotification::class)->sole();
    expect($notice->data['statement_id'])->toBe($this->statement->getKey())
        ->and($notice->data['error'])->toBe('Unable to read the OFX statement.')
        ->and($disk->allFiles('statement-imports'))->toBe([])
        ->and($this->statement->fresh()->getRawOriginal())->toBe($statement)
        ->and($this->statement->transactions()->sole()->getRawOriginal())->toBe($original)
        ->and(AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($audit)
        ->and($this->account->fresh()->balance)->toBe($this->account->balance)->and(JournalEntry::count())->toBe(0);

    $retry = UploadedFile::fake()->createWithContent('corrected.ofx', '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>
        <STMTTRN><DTPOSTED>20261119</DTPOSTED><MEMO>Corrected receipt</MEMO><TRNAMT>5.32</TRNAMT></STMTTRN>
        </BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>')->mimeType('application/x-ofx');
    Livewire::test(ListBankStatements::class)
        ->callAction(TestAction::make('import')->table($this->statement), data: ['statement_file' => $retry])
        ->assertHasNoActionErrors()->assertNotified('Import Complete');
    $imported = $this->statement->transactions()->where('description', 'Corrected receipt')->sole();
    expect($imported->amount)->toBe('5.32')->and($imported->transaction_date->toDateString())->toBe('2026-11-19')
        ->and($imported->reconciled)->toBeFalse()
        ->and($imported->auditLogs()->sole()->user_id)->toBe($this->owner->getKey())
        ->and($this->statement->transactions()->count())->toBe(2)
        ->and($this->statement->fresh()->getRawOriginal())->toBe($statement)
        ->and($disk->allFiles('statement-imports'))->toBe([])
        ->and($this->account->fresh()->balance)->toBe($this->account->balance)->and(JournalEntry::count())->toBe(0);
});

it('retains valid legacy statement rows after isolated date errors', function (string $format, string $file): void {
    $disk = Storage::fake('local');
    $disk->put('synthetic.'.$format, $file);
    $importer = app(BankStatementImportService::class);
    $transactions = match ($format) {
        'ofx' => $importer->importFromOfx($disk->path('synthetic.ofx'), $this->statement),
        'qif' => $importer->importFromQif($disk->path('synthetic.qif'), $this->statement),
        'camt' => $importer->importFromCamt($disk->path('synthetic.camt'), $this->statement),
    };

    expect($transactions->pluck('amount')->all())->toBe(['12.09'])
        ->and($this->statement->transactions()->sole()->transaction_date->toDateString())->toBe('2026-11-06')
        ->and($this->statement->transactions()->sole()->description)->toBe('Synthetic receipt')
        ->and($this->statement->fresh()->reconciled)->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);
})->with([
    'OFX after invalid date' => ['ofx', '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>
        <STMTTRN><DTPOSTED>invalid-date</DTPOSTED><TRNAMT>900.00</TRNAMT></STMTTRN>
        <STMTTRN><DTPOSTED>20261106</DTPOSTED><MEMO>Synthetic receipt</MEMO><TRNAMT>12.09</TRNAMT></STMTTRN>
        </BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'],
    'QIF trailing valid record' => ['qif', "!Type:Bank\nDinvalid-date\nT900.00\n^\nD11/06/2026\nT12.09\nMSynthetic receipt\n"],
    'CAMT fallback memo after invalid date' => ['camt', '<Document><Ntry><Amt>900.00</Amt><BookgDt><Dt>invalid-date</Dt></BookgDt></Ntry>
        <Ntry><Amt>12.09</Amt><CdtDbtInd>CRDT</CdtDbtInd><BookgDt><Dt>2026-11-06</Dt></BookgDt>
        <AddtlNtryInf>Synthetic receipt</AddtlNtryInf></Ntry></Document>'],
]);

it('declines a persisted legacy sub-cent amount without altering bank or ledger state', function (): void {
    $row = Transaction::factory()->create(['team_id' => $this->workspace->getKey(), 'account_id' => $this->account->getKey(),
        'bank_statement_id' => $this->statement->getKey(), 'transaction_date' => '2026-11-16', 'amount' => '10.00',
        'currency_id' => $this->account->currency_id, 'reconciled' => false]);
    // SQLite NUMERIC retained values from older imports before the CSV cent check.
    expect(DB::getDriverName())->toBe('sqlite');
    DB::table('transactions')->where('transaction_id', $row->getKey())->update(['amount' => '10.005']);
    $before = $row->fresh()->getRawOriginal();
    Sanctum::actingAs($this->owner->fresh(), ['general-ledger:read']);
    $this->getJson('/api/v1/general-ledger/bank-reconciliation/'.$this->statement->getKey())
        ->assertUnprocessable()->assertJsonPath('message', 'Bank reconciliation requires exact amounts to the cent.');
    expect($row->fresh()->getRawOriginal())->toBe($before)->and($this->statement->fresh()->reconciled)->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);
});

it('warns about rejected records without turning missing dates into current-day transactions', function (): void {
    $this->actingAs($this->owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    Storage::fake('local');

    $csv = "Date,Description,Amount\n2026-11-02,Fictional valid row,15.01\n,Fictional missing date,500.00\n"
        ."bad-date,Fictional invalid date,400.00\n2026-11-03,Fictional sub-cent row,12.345\n2026-11-03,Missing amount\n\n";
    $makeUpload = fn () => UploadedFile::fake()->createWithContent('fictional-mixed.csv', $csv)->mimeType('text/csv');
    $import = TestAction::make('import')->table($this->statement);

    Livewire::test(ListBankStatements::class)->callAction($import, data: ['statement_file' => $makeUpload()])
        ->assertHasNoActionErrors()->assertNotified('CSV import needs review');
    $summary = $this->owner->notifications()->latest()->firstOrFail()->data;
    expect($summary['title'])->toBe('CSV import needs review')
        ->and($summary['body'])->toContain('Imported 1', 'Rejected 4', '3, 4, 5, 6');
    $row = $this->statement->transactions()->sole();
    expect($row->amount)->toBe('15.01')
        ->and($row->transaction_date->toDateString())->toBe('2026-11-02')
        ->and($row->reconciled)->toBeFalse()
        ->and($this->statement->fresh()->reconciled)->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);

    Livewire::test(ListBankStatements::class)->callAction($import, data: ['statement_file' => $makeUpload()])
        ->assertHasNoActionErrors()->assertNotified('CSV import needs review');
    expect($this->statement->transactions()->count())->toBe(1)
        ->and($this->statement->transactions()->sole()->getKey())->toBe($row->getKey());
});

it('rolls back valid CSV records if a later record hits an unexpected write failure', function (): void {
    $disk = Storage::fake('local');
    $disk->put('fixture-write-failure.csv',
        "Date,Description,Amount\n2026-11-01,Earlier valid row,10.00\n2026-11-02,Synthetic database error,20.00\n");
    Transaction::creating(static function (Transaction $row): void {
        if ($row->description === 'Synthetic database error') {
            throw new RuntimeException('Synthetic transaction write failed.');
        }
    });

    expect(fn () => app(BankStatementImportService::class)->importCsvWithSummary(
        $disk->path('fixture-write-failure.csv'), $this->statement,
    ))->toThrow(RuntimeException::class, 'Synthetic transaction write failed.')
        ->and($this->statement->transactions()->count())->toBe(0)
        ->and($this->statement->fresh()->reconciled)->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);
});

it('reports a clean bank CSV import and an idempotent clean retry without a warning', function (): void {
    $this->actingAs($this->owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    Storage::fake('local');

    $upload = fn () => UploadedFile::fake()->createWithContent('fictional-clean.csv',
        "Date,Description,Amount\n2026-11-16,Fictional receipt,50.00\n")->mimeType('text/csv');
    $action = TestAction::make('import')->table($this->statement);

    Livewire::test(ListBankStatements::class)->callAction($action, data: ['statement_file' => $upload()])
        ->assertHasNoActionErrors()->assertNotified('Import Complete');
    $first = $this->statement->transactions()->sole();
    expect($first->amount)->toBe('50.00')
        ->and($first->reconciled)->toBeFalse();

    Livewire::test(ListBankStatements::class)->callAction($action, data: ['statement_file' => $upload()])
        ->assertHasNoActionErrors()->assertNotified('Import Complete');
    expect($this->statement->transactions()->sole()->getKey())->toBe($first->getKey())
        ->and($this->owner->notifications()->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
});

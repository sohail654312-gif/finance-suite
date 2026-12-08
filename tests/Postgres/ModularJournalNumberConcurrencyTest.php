<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('serializes numbering for the first journals of a book on PostgreSQL', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);

    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $entity = LegalEntity::create(['team_id' => $team->getKey(), 'name' => 'Number allocation entity', 'currency_code' => 'USD']);
    $book = Book::create(['legal_entity_id' => $entity->getKey(), 'name' => 'Number allocation book', 'code' => 'SEQ', 'accounting_basis' => 'accrual']);
    $cash = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => '1000', 'name' => 'Cash', 'type' => 'asset', 'normal_balance' => 'debit']);
    $revenue = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => '4000', 'name' => 'Revenue', 'type' => 'revenue', 'normal_balance' => 'credit']);

    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (! $app->environment('testing') || Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'modular_journal_number_race'");
        $entry = app(Liberu\Accounting\GeneralLedger\Actions\CreateJournal::class)->handle(
            ['book_id' => (int) $argv[1], 'entry_date' => '2026-06-01'],
            [['account_id' => (int) $argv[2], 'debit' => '12.34'], ['account_id' => (int) $argv[3], 'credit' => '12.34']],
        );
        echo $entry->entry_number;
        PHP;
    $process = new Process([PHP_BINARY, '-r', $worker, (string) $book->getKey(), (string) $cash->getKey(), (string) $revenue->getKey()], base_path(), timeout: 30);

    try {
        DB::beginTransaction();
        Book::query()->lockForUpdate()->findOrFail($book->getKey());
        $process->start();
        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiter = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'modular_journal_number_race' AND wait_event_type = 'Lock'");
            if ((int) $waiter->total === 1) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline && $process->isRunning());
        expect((int) $waiter->total)->toBe(1);

        $first = app(CreateJournal::class)->handle(
            ['book_id' => $book->getKey(), 'entry_date' => '2026-06-01'],
            [['account_id' => $cash->getKey(), 'debit' => '12.34'], ['account_id' => $revenue->getKey(), 'credit' => '12.34']],
        );
        DB::commit();
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop();
        }
    }

    $second = JournalEntry::query()->where('book_id', $book->getKey())->where('id', '!=', $first->getKey())->sole();
    expect($first->entry_number)->toBe('JE-2026-000001')->and($process->getOutput())->toBe('JE-2026-000002')
        ->and($second->entry_number)->toBe('JE-2026-000002')
        ->and($second->totalDebits())->toBe('12.34')->and($second->totalCredits())->toBe('12.34');
});

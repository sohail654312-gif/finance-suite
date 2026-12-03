<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Services\TenantProvisioningService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
});

it('holds a consistent financial snapshot while a real second connection waits to write', function (string $operation): void {
    $owner = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $owner->getKey(), 'name' => 'Report snapshot', 'personal_team' => false]);
    $owner->forceFill(['current_team_id' => $team->getKey()])->save();
    $this->actingAs($owner->fresh());
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $cash = Account::where('team_id', $team->getKey())->where('account_number', 1000)->sole();
    $revenue = Account::where('team_id', $team->getKey())->where('account_number', 4000)->sole();
    $entry = JournalEntry::factory()->create(['team_id' => $team->getKey(), 'entry_date' => '2026-06-01', 'cash_flow_activity' => 'operating']);
    $entry->lines()->create(['account_id' => $cash->getKey(), 'debit_amount' => '20.00', 'credit_amount' => '0.00']);
    $entry->lines()->create(['account_id' => $revenue->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '20.00']);
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') { exit(90); }
        $teamId = (int) $argv[2];
        Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail((int) $argv[3]));
        if ($argv[1] === 'report') {
            Illuminate\Support\Facades\DB::statement("SET application_name = 'financial_report_reader'");
            app(App\Services\FinancialReportSnapshot::class)->read([$teamId], function () use ($teamId): void {
                $read = function () use ($teamId): array {
                    $report = app(App\Services\FinancialStatementService::class)->withTeam($teamId)->balanceSheet(Carbon\Carbon::parse('2026-06-30'));
                    return ['assets' => $report['assets']['total'], 'accounts' => App\Models\Account::where('team_id', $teamId)->count(),
                        'name' => App\Models\Account::where('team_id', $teamId)->where('account_number', 1000)->value('account_name')];
                };
                $before = $read();
                echo "snapshot-ready\n"; flush();
                if (trim((string) fgets(STDIN)) !== 'release') { exit(91); }
                echo json_encode(['before' => $before, 'after' => $read()])."\n";
            });
        } else {
            Illuminate\Support\Facades\DB::statement("SET application_name = 'financial_report_writer'");
            echo "writer-ready\n"; flush();
            if (trim((string) fgets(STDIN)) !== 'go') { exit(92); }
            match ($argv[1]) {
                'posting' => App\Models\JournalEntry::findOrFail((int) $argv[4])->post(),
                'account creation' => App\Models\Account::create(['team_id' => $teamId, 'account_number' => 999111, 'account_name' => 'New account',
                    'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => '0.00', 'opening_balance' => '0.00']),
                'account edit' => App\Models\Account::where('team_id', $teamId)->where('account_number', 1000)->sole()->update(['account_name' => 'Reviewed cash']),
            };
        }
        PHP;
    $processes = [];
    $inputs = [];
    try {
        foreach (['report', $operation] as $role) {
            $process = new Process([PHP_BINARY, '-r', $worker, $role, (string) $team->getKey(), (string) $owner->getKey(), (string) $entry->getKey()], base_path(), timeout: 45);
            $input = new InputStream();
            $process->setInput($input);
            $process->start();
            $processes[] = $process;
            $inputs[] = $input;
        }
        foreach ($processes as $index => $process) {
            $marker = $index === 0 ? 'snapshot-ready' : 'writer-ready';
            $deadline = microtime(true) + 15;
            while (! str_contains($process->getOutput(), $marker) && $process->isRunning() && microtime(true) < $deadline) {
                $process->checkTimeout();
                usleep(20_000);
            }
            expect($process->getOutput())->toContain($marker);
        }
        $inputs[1]->write("go\n");
        $inputs[1]->close();
        $deadline = microtime(true) + 10;
        do {
            // Symfony advances InputStream writes when it services the process pipes.
            $processes[1]->getOutput();
            $processes[1]->checkTimeout();
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'financial_report_writer' AND wait_event_type = 'Lock'");
            if ((int) $waiting->total === 1) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect((int) $waiting->total)->toBe(1, $processes[1]->getOutput().$processes[1]->getErrorOutput());
        $inputs[0]->write("release\n");
        $inputs[0]->close();
        foreach ($processes as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        }
        $result = json_decode(explode("\n", trim($processes[0]->getOutput()))[1], true, flags: JSON_THROW_ON_ERROR);
        expect($result['before'])->toBe($result['after'])->and($result['before']['assets'])->toBe('0.00');
        if ($operation === 'posting') {
            expect($cash->fresh()->balance)->toBe('20.00')->and($entry->fresh()->is_posted)->toBeTrue();
        } elseif ($operation === 'account creation') {
            expect(Account::where('team_id', $team->getKey())->count())->toBe($result['before']['accounts'] + 1);
        } else {
            expect($cash->fresh()->account_name)->toBe('Reviewed cash');
        }
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
})->with(['posting', 'account creation', 'account edit']);

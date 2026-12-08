<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Liberu\Accounting\ChartOfAccounts\Actions\SaveAccount;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\Depreciation\Actions\CreateDepreciationSchedule;
use Liberu\Accounting\Depreciation\Actions\RunDepreciation;
use Liberu\Accounting\Depreciation\Models\DepreciationSchedule;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('serializes two writers for a year-end depreciation run or a chart reparenting', function (string $operation): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());

    if ($operation === 'depreciation') {
        $schedule = app(CreateDepreciationSchedule::class)->handle(['team_id' => $team->getKey(), 'asset_ref' => 'RACE-ASSET',
            'book_ref' => 'RACE-PKR', 'method' => 'straight_line', 'useful_life_months' => 12, 'cost' => '1200.12',
            'residual_value' => '0.00', 'start_date' => '2026-12-01', 'currency' => 'PKR']);
        $lock = DepreciationSchedule::query()->whereKey($schedule->getKey());
        $args = [(string) $schedule->getKey(), ''];
    } else {
        $entity = LegalEntity::create(['team_id' => $team->getKey(), 'name' => 'Synthetic PKR chart', 'currency_code' => 'PKR']);
        $account = fn (string $code): Account => app(SaveAccount::class)->handle([
            'legal_entity_id' => $entity->getKey(), 'code' => $code, 'name' => 'Asset '.$code, 'type' => 'asset',
        ]);
        $root = $account('1000');
        $child = $account('1100');
        $lock = LegalEntity::query()->whereKey($entity->getKey());
        $args = [(string) $root->getKey(), (string) $child->getKey()];
    }

    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (! $app->environment('testing') || Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'year_end_guard_race'");
        try {
            if ($argv[1] === 'depreciation') {
                $schedule = Liberu\Accounting\Depreciation\Models\DepreciationSchedule::findOrFail($argv[2]);
                app(Liberu\Accounting\Depreciation\Actions\RunDepreciation::class)->handle($schedule, '2026-12-01', '2026-12-31');
            } else {
                $root = Liberu\Accounting\ChartOfAccounts\Models\Account::findOrFail($argv[2]);
                app(Liberu\Accounting\ChartOfAccounts\Actions\SaveAccount::class)->handle(['parent_id' => (int) $argv[3]], $root);
            }
        } catch (Liberu\Accounting\Depreciation\Exceptions\InvalidDepreciation | Liberu\Accounting\ChartOfAccounts\Exceptions\InvalidAccountHierarchy $exception) {
            echo $exception->getMessage();
            exit(0);
        }
        exit(91);
        PHP;
    $process = new Process([PHP_BINARY, '-r', $worker, $operation, ...$args], base_path(), timeout: 30);
    try {
        DB::beginTransaction();
        $lock->lockForUpdate()->firstOrFail();
        $process->start();
        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'year_end_guard_race' AND wait_event_type = 'Lock'");
            if ((int) $waiting->total === 1) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline && $process->isRunning());
        expect((int) $waiting->total)->toBe(1);
        if ($operation === 'depreciation') {
            app(RunDepreciation::class)->handle($schedule, '2026-12-01', '2026-12-31');
        } else {
            app(SaveAccount::class)->handle(['parent_id' => $root->getKey()], $child);
        }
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

    if ($operation === 'depreciation') {
        expect($process->getOutput())->toContain('already exists')
            ->and($schedule->runs()->sole()->accumulated_amount)->toBe('100.01');
    } else {
        expect($process->getOutput())->toContain('descendants')
            ->and($root->fresh()->parent_id)->toBeNull()
            ->and($child->fresh()->parent_id)->toBe($root->getKey());
    }
})->with(['depreciation', 'chart']);

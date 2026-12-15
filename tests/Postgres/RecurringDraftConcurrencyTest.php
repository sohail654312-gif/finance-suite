<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('creates one draft for a due occurrence when two PostgreSQL workers start together', function (): void {
    expect(app()->environment())->toBe('testing')
        ->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $customer = Customer::factory()->create(['team_id' => $team->id]);
    $template = Invoice::factory()->create(['team_id' => $team->id, 'customer_id' => $customer->id,
        'invoice_date' => '2026-12-01', 'total_amount' => '28.20', 'is_recurring' => true,
        'recurrence_frequency' => 'monthly', 'recurrence_start' => '2026-12-01', 'recurrence_end' => '2026-12-01']);
    $workerCode = <<<'WORKER'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (! $app->environment('testing') || Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'synthetic_recurring_draft_test'");
        Carbon\Carbon::setTestNow('2026-12-08 00:00:00');
        $invoice = App\Models\Invoice::findOrFail((int) $argv[1]);
        echo "ready\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }
        echo 'generated='.$invoice->generateDue()."\n";
        WORKER;
    $processes = [];
    $inputs = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $process = new Process([PHP_BINARY, '-r', $workerCode, (string) $template->id], base_path(), timeout: 30);
            $input = new InputStream();
            $process->setInput($input);
            $process->start();
            $processes[] = $process;
            $inputs[] = $input;
        }
        foreach ($processes as $process) {
            $deadline = microtime(true) + 10;
            while (! str_contains($process->getOutput(), "ready\n") && $process->isRunning() && microtime(true) < $deadline) {
                $process->checkTimeout();
                usleep(20_000);
            }
            expect($process->getOutput())->toContain("ready\n");
        }

        DB::beginTransaction();
        Invoice::whereKey($template->id)->lockForUpdate()->firstOrFail();
        foreach ($inputs as $input) {
            $input->write("go\n");
            $input->close();
        }
        $deadline = microtime(true) + 10;
        do {
            foreach ($processes as $process) {
                $process->isRunning();
                $process->checkTimeout();
            }
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'synthetic_recurring_draft_test' AND wait_event_type = 'Lock'");
            if ((int) $waiting->total === 2) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect((int) $waiting->total)->toBe(2);
        DB::commit();

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0);
            $output = trim($process->getOutput());
            expect($output)->toMatch('/^ready\ngenerated=[01]$/D');
            $results[] = substr($output, -1);
        }
        sort($results);
        expect($results)->toBe(['0', '1']);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    $child = Invoice::where('team_id', $team->id)->where('is_recurring', false)->sole();
    expect($child->journal_entry_id)->toBeNull()
        ->and($child->total_amount)->toBe('28.20')
        ->and($child->invoice_date->toDateString())->toBe('2026-12-01')
        ->and($template->fresh()->last_generated->toDateString())->toBe('2026-12-01')
        ->and(JournalEntry::where('team_id', $team->id)->count())->toBe(0);
});

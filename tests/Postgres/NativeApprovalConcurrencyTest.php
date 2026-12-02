<?php

declare(strict_types=1);

use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing')
        ->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
});

it('serializes competing native approval decisions against one persisted candidate', function (string $contender): void {
    Notification::fake();
    $maker = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($maker);
    $this->actingAs($maker->fresh());
    setPermissionsTeamId($team->getKey());
    Role::findOrCreate('manager', 'web');
    $checker = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($checker, ['role' => 'accountant']);
    $checker->assignRole('manager');
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'Bill',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $bill = Bill::factory()->create(['team_id' => $team->getKey(), 'total_amount' => '100.01']);
    $bill->submitForApproval();
    $request = $bill->approvalRequest()->firstOrFail();
    $step = $request->steps()->firstOrFail();
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\Notification::fake();
        Illuminate\Support\Facades\DB::statement("SET application_name = 'native_approval_race'");
        $step = App\Models\ApprovalStep::findOrFail((int) $argv[2]);
        $checker = App\Models\User::findOrFail((int) $argv[3]);
        echo "ready\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }
        try {
            $service = app(App\Services\ApprovalService::class);
            if ($argv[1] === 'approve') {
                $service->approve($step, $checker);
            } else {
                $service->reject($step, $checker, 'Synthetic independent rejection');
            }
            echo 'won='.$argv[1]."\n";
        } catch (App\Exceptions\ApprovalDeniedException $exception) {
            if ($exception->getMessage() !== 'User may not act on this approval step or the submitted document has changed.') {
                throw $exception;
            }
            echo 'denied='.$argv[1]."\n";
        }
        PHP;

    $processes = [];
    $inputs = [];
    try {
        foreach (['approve', $contender] as $operation) {
            $process = new Process([PHP_BINARY, '-r', $worker, $operation, (string) $step->getKey(), (string) $checker->getKey()], base_path(), timeout: 40);
            $input = new InputStream();
            $process->setInput($input);
            $process->start();
            $processes[] = $process;
            $inputs[] = $input;
        }
        foreach ($processes as $process) {
            $deadline = microtime(true) + 15;
            while (! str_contains($process->getOutput(), "ready\n") && $process->isRunning() && microtime(true) < $deadline) {
                $process->checkTimeout();
                usleep(20_000);
            }
            expect($process->getOutput())->toContain("ready\n");
        }

        DB::beginTransaction();
        Bill::whereKey($bill->getKey())->lockForUpdate()->firstOrFail();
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
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'native_approval_race' AND wait_event_type = 'Lock'");
            if ((int) $waiting->total === 2) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect((int) $waiting->total)->toBe(2);
        DB::commit();

        foreach ($processes as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        }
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

    $outputs = array_map(fn (Process $process): string => $process->getOutput(), $processes);
    expect(count(array_filter($outputs, fn (string $output): bool => str_contains($output, 'won='))))->toBe(1)
        ->and(count(array_filter($outputs, fn (string $output): bool => str_contains($output, 'denied='))))->toBe(1);
    $storedRequest = $request->fresh();
    $storedStep = $step->fresh();
    expect($storedRequest->status)->toBe($storedStep->status)
        ->and($bill->fresh()->approval_status)->toBe($storedRequest->status)
        ->and($storedStep->decided_by)->toBe($checker->getKey())
        ->and($storedStep->decided_at)->not->toBeNull()
        ->and($storedRequest->requested_by)->toBe($maker->getKey())
        ->and($storedRequest->approved_amount)->toBe('100.01')
        ->and($storedRequest->candidate_fingerprint)->toHaveLength(64)
        ->and($bill->fresh()->total_amount)->toBe('100.01')
        ->and($bill->approvalRequest()->count())->toBe(1);
    if ($storedRequest->status === 'approved') {
        app(ApprovalService::class)->assertApproved($bill->fresh());
        expect($storedStep->reason)->toBeNull();
    } else {
        expect($contender)->toBe('reject')->and($storedRequest->status)->toBe('rejected')
            ->and($storedStep->reason)->toBe('Synthetic independent rejection');
    }
})->with(['approve', 'reject']);

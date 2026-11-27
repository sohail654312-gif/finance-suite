<?php

declare(strict_types=1);

use App\Models\Bill;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Models\VendorCreditApplication;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing')
        ->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    // Preserve the preceding ledger fixtures for the combined restore proof.
    // Each case owns distinct teams, vendors, bills and credit rows.
    $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
});

it('serializes competing vendor credits against the persisted credit and bill limits', function (string $shared): void {
    $user = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $user->id, 'name' => 'Synthetic credit contention', 'personal_team' => false]);
    $vendor = Vendor::factory()->create(['team_id' => $team->id]);
    $credit = VendorCredit::create(['vendor_id' => $vendor->getKey(), 'credit_date' => '2026-06-01', 'total_amount' => '100.00']);
    $otherCredit = $shared === 'bill'
        ? VendorCredit::create(['vendor_id' => $vendor->getKey(), 'credit_date' => '2026-06-01', 'total_amount' => '100.00'])
        : $credit;
    $attributes = ['vendor_id' => $vendor->getKey(), 'team_id' => $team->id, 'bill_date' => '2026-06-01',
        'due_date' => '2026-06-30', 'total_amount' => '100.00', 'amount_paid' => '0.00', 'status' => 'open', 'payment_status' => 'unpaid'];
    $bill = Bill::factory()->create($attributes);
    $otherBill = $shared === 'credit' ? Bill::factory()->create($attributes) : $bill;
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'vendor_credit_allocation_race'");
        $credit = App\Models\VendorCredit::findOrFail((int) $argv[1]);
        echo "ready\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }
        try {
            $credit->applyToBill((int) $argv[2], '60.00');
            echo "allocated\n";
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'Credit application exceeds the remaining credit or unpaid bill balance.') {
                throw $e;
            }
            echo "denied\n";
        }
        PHP;

    $processes = [];
    $inputs = [];
    try {
        foreach ([[$credit, $bill], [$otherCredit, $otherBill]] as [$source, $target]) {
            $process = new Process([PHP_BINARY, '-r', $worker, (string) $source->getKey(), (string) $target->getKey()], base_path(), timeout: 40);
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
        $shared === 'credit'
            ? VendorCredit::whereKey($credit->getKey())->lockForUpdate()->firstOrFail()
            : Bill::whereKey($bill->getKey())->lockForUpdate()->firstOrFail();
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
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'vendor_credit_allocation_race' AND wait_event_type = 'Lock'");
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
    expect(count(array_filter($outputs, fn (string $output): bool => str_contains($output, "allocated\n"))))->toBe(1)
        ->and(count(array_filter($outputs, fn (string $output): bool => str_contains($output, "denied\n"))))->toBe(1)
        ->and(VendorCreditApplication::whereIn('vendor_credit_id', [$credit->getKey(), $otherCredit->getKey()])->count())->toBe(1)
        ->and(VendorCreditApplication::whereIn('vendor_credit_id', [$credit->getKey(), $otherCredit->getKey()])->sole()->amount_applied)->toBe('60.00');
    $aggregate = '0.00';
    foreach (VendorCredit::where('team_id', $team->id)->get() as $storedCredit) {
        $aggregate = bcadd($aggregate, $storedCredit->amount_applied, 2);
        expect(bcadd($storedCredit->amount_applied, $storedCredit->amount_remaining, 2))->toBe('100.00');
    }
    expect($aggregate)->toBe('60.00');
})->with(['credit', 'bill']);

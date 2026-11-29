<?php

declare(strict_types=1);

use App\Models\Bill;
use App\Models\BillPayment;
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
    // Keep the preceding ledger and allocation fixtures for the combined restore proof.
    $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
});

it('serializes cash payments and credit applications against one persisted bill settlement limit', function (string $contender): void {
    $user = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $user->getKey(), 'name' => 'Synthetic settlement contention', 'personal_team' => false]);
    $vendor = Vendor::factory()->create(['team_id' => $team->getKey()]);
    $credit = VendorCredit::create(['vendor_id' => $vendor->getKey(), 'credit_date' => '2026-11-01', 'total_amount' => '100.00']);
    $bill = Bill::factory()->create([
        'vendor_id' => $vendor->getKey(), 'team_id' => $team->getKey(), 'bill_date' => '2026-11-01',
        'due_date' => '2027-01-01', 'total_amount' => '100.00', 'amount_paid' => '0.00',
        'status' => 'open', 'payment_status' => 'unpaid',
    ]);
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'bill_settlement_race'");
        $bill = App\Models\Bill::findOrFail((int) $argv[2]);
        $credit = App\Models\VendorCredit::findOrFail((int) $argv[3]);
        echo "ready\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }
        try {
            if ($argv[1] === 'cash') {
                $bill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '60.00', 'payment_method' => 'bank_transfer']);
            } else {
                $credit->applyToBill((int) $bill->getKey(), '60.00');
            }
            echo "settled\n";
        } catch (DomainException $e) {
            $expected = $argv[1] === 'cash'
                ? 'Bill payment exceeds the remaining unpaid balance.'
                : 'Credit application exceeds the remaining credit or unpaid bill balance.';
            if ($e->getMessage() !== $expected) {
                throw $e;
            }
            echo "denied\n";
        }
        PHP;

    $processes = [];
    $inputs = [];
    try {
        foreach (['cash', $contender] as $operation) {
            $process = new Process([PHP_BINARY, '-r', $worker, $operation, (string) $bill->getKey(), (string) $credit->getKey()], base_path(), timeout: 40);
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
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'bill_settlement_race' AND wait_event_type = 'Lock'");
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
    expect(count(array_filter($outputs, fn (string $output): bool => str_contains($output, "settled\n"))))->toBe(1)
        ->and(count(array_filter($outputs, fn (string $output): bool => str_contains($output, "denied\n"))))->toBe(1);
    $payments = BillPayment::where('bill_id', $bill->getKey())->get();
    $applications = VendorCreditApplication::where('bill_id', $bill->getKey())->get();
    $cash = '0.00';
    foreach ($payments as $payment) {
        $cash = bcadd($cash, (string) $payment->getRawOriginal('amount'), 2);
    }
    $applied = '0.00';
    foreach ($applications as $application) {
        $applied = bcadd($applied, (string) $application->getRawOriginal('amount_applied'), 2);
    }
    expect($payments->count() + $applications->count())->toBe(1)
        ->and(bcadd($cash, $applied, 2))->toBe('60.00')
        ->and($bill->fresh()->amount_paid)->toBe($cash)
        ->and($bill->fresh()->amount_due)->toBe('40.00')
        ->and($credit->fresh()->amount_applied)->toBe($applied)
        ->and($credit->fresh()->amount_remaining)->toBe(bcsub('100.00', $applied, 2));
    if ($contender === 'cash') {
        expect($payments)->toHaveCount(1)->and($applications)->toBeEmpty()
            ->and($bill->fresh()->payment_status)->toBe('partial');
    }
})->with(['cash', 'credit']);

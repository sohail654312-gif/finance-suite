<?php

declare(strict_types=1);

use App\Models\CreditMemo;
use App\Models\CreditMemoApplication;
use App\Models\CreditMemoItem;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing')
        ->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    // Preserve earlier committed fixtures for the combined database restore proof.
    $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
});

it('serializes customer credit applications and source item edits without partial financial writes', function (string $contender): void {
    $user = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $user->getKey(), 'name' => 'Synthetic customer credit contention', 'personal_team' => false]);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(), 'total_amount' => '100.00']);
    $memo = CreditMemo::create([
        'team_id' => $team->getKey(), 'customer_id' => $customer->getKey(), 'invoice_id' => $invoice->getKey(),
        'credit_memo_date' => '2026-11-01', 'total_amount' => '100.00', 'status' => 'open',
    ]);
    $item = $memo->items()->create(['description' => 'Synthetic source credit', 'quantity' => 1, 'unit_price' => '100.00']);
    expect($memo->fresh()->total_amount)->toBe('100.00')->and($item->fresh()->amount)->toBe('100.00');
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'customer_credit_race'");
        $memo = App\Models\CreditMemo::findOrFail((int) $argv[2]);
        $item = App\Models\CreditMemoItem::findOrFail((int) $argv[4]);
        echo "ready\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }
        try {
            if ($argv[1] === 'apply') {
                $memo->applyToInvoice((int) $argv[3], '60.00', '2026-11-02');
            } elseif (! $item->update(['unit_price' => '50.00'])) {
                throw new RuntimeException('The item update was not persisted.');
            }
            echo 'won='.$argv[1]."\n";
        } catch (DomainException $e) {
            $expected = $argv[1] === 'apply'
                ? 'Cannot apply more than the remaining credit memo amount.'
                : 'Credit memo total cannot be less than its applications.';
            if ($e->getMessage() !== $expected) {
                throw $e;
            }
            echo 'denied='.$argv[1]."\n";
        }
        PHP;

    $processes = [];
    $inputs = [];
    try {
        foreach (['apply', $contender] as $operation) {
            $process = new Process([PHP_BINARY, '-r', $worker, $operation, (string) $memo->getKey(), (string) $invoice->getKey(), (string) $item->getKey()], base_path(), timeout: 40);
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
        CreditMemo::whereKey($memo->getKey())->lockForUpdate()->firstOrFail();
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
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'customer_credit_race' AND wait_event_type = 'Lock'");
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
    $stored = $memo->fresh();
    $storedItem = $item->fresh();
    $applications = CreditMemoApplication::where('credit_memo_id', $memo->getKey())->get();
    $applied = '0.00';
    foreach ($applications as $application) {
        $applied = bcadd($applied, (string) $application->getRawOriginal('amount_applied'), 2);
        expect($application->invoice_id)->toBe($invoice->getKey());
    }
    expect(bccomp($applied, $stored->total_amount, 2))->toBeLessThanOrEqual(0)
        ->and($stored->amount_applied)->toBe($applied)
        ->and($stored->amount_remaining)->toBe(bcsub($stored->total_amount, $applied, 2))
        ->and($stored->subtotal_amount)->toBe($storedItem->amount)
        ->and($stored->total_amount)->toBe(bcadd($storedItem->amount, $storedItem->tax_amount, 2))
        ->and($storedItem->quantity)->toBe(1)
        ->and($storedItem->credit_memo_id)->toBe($memo->getKey())
        ->and($stored->status)->toBe('open');
    if ($applications->isNotEmpty()) {
        expect($applications)->toHaveCount(1)->and($applied)->toBe('60.00')
            ->and($stored->total_amount)->toBe('100.00')
            ->and($stored->amount_remaining)->toBe('40.00')
            ->and($storedItem->unit_price)->toBe('100.00')
            ->and($storedItem->amount)->toBe('100.00');
    } else {
        expect($contender)->toBe('item')->and($applied)->toBe('0.00')
            ->and($stored->total_amount)->toBe('50.00')
            ->and($stored->amount_remaining)->toBe('50.00')
            ->and($storedItem->unit_price)->toBe('50.00')
            ->and($storedItem->amount)->toBe('50.00');
    }
    expect(CreditMemoItem::where('credit_memo_id', $memo->getKey())->count())->toBe(1);
})->with(['apply', 'item']);

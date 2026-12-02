<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Bill;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BillPostingService;
use App\Services\FinancialStatementService;
use App\Services\TenantProvisioningService;
use Carbon\Carbon;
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

it('serializes native payable posting with exact persisted source values and retry safe journals', function (string $operation): void {
    $owner = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $owner->getKey(), 'name' => 'Native payable contention', 'personal_team' => false]);
    $owner->forceFill(['current_team_id' => $team->getKey()])->save();
    $this->actingAs($owner->fresh());
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $vendor = Vendor::factory()->create(['team_id' => $team->getKey()]);
    $expense = Account::where('team_id', $team->getKey())->where('account_number', 5100)->sole();
    $bill = Bill::factory()->create(['team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(),
        'bill_date' => '2026-06-01', 'due_date' => '2027-01-01', 'status' => 'open', 'total_amount' => '0.00']);
    $line = $bill->items()->create(['account_id' => $expense->getKey(), 'description' => 'Persisted supplier service', 'quantity' => 1, 'unit_price' => '60.02']);
    $bill->refresh();
    $payments = [];
    if ($operation !== 'bill') {
        app(BillPostingService::class)->post($bill);
        $payments[] = $bill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '30.01']);
        $payments[] = $operation === 'partial payments' ? $bill->recordPayment(['payment_date' => '2026-06-02', 'amount' => '30.01']) : $payments[0];
    }
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'native_payable_posting_race'");
        Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail((int) $argv[3]));
        $source = $argv[1] === 'bill' ? App\Models\Bill::findOrFail((int) $argv[2]) : App\Models\BillPayment::findOrFail((int) $argv[2]);
        echo "ready\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }
        $service = $argv[1] === 'bill' ? app(App\Services\BillPostingService::class) : app(App\Services\BillPaymentPostingService::class);
        $entry = $service->post($source);
        echo 'journal='.$entry->getKey()."\n";
        PHP;
    $processes = [];
    $inputs = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $id = $operation === 'bill' ? $bill->getKey() : $payments[$i]->getKey();
            $process = new Process([PHP_BINARY, '-r', $worker, $operation === 'bill' ? 'bill' : 'payment', (string) $id, (string) $owner->getKey()], base_path(), timeout: 40);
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
        if ($operation === 'bill') {
            DB::table('bills')->where('bill_id', $bill->getKey())->update(['subtotal_amount' => '75.03', 'total_amount' => '75.03']);
            DB::table('bill_items')->where('item_id', $line->getKey())->update(['unit_price' => '75.03', 'amount' => '75.03']);
        } elseif ($operation === 'payment') {
            DB::table('bill_payments')->where('payment_id', $payments[0]->getKey())->update(['amount' => '60.02']);
            DB::table('bills')->where('bill_id', $bill->getKey())->update(['amount_paid' => '60.02', 'status' => 'paid', 'payment_status' => 'paid']);
        }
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
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'native_payable_posting_race' AND wait_event_type = 'Lock'");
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
    expect(JournalEntry::where('is_posted', true)->count())->toBe($operation === 'bill' ? 1 : ($operation === 'payment' ? 2 : 3))
        ->and(Account::where('team_id', $team->getKey())->where('account_number', 2000)->sole()->balance)->toBe($operation === 'bill' ? '75.03' : '0.00')
        ->and($bill->fresh()->journalEntry->is_posted)->toBeTrue();
    if ($operation !== 'bill') {
        expect(Account::where('team_id', $team->getKey())->where('account_number', 1000)->sole()->balance)->toBe('-60.02')
            ->and($bill->fresh()->amount_due)->toBe('0.00');
    }
    $report = app(FinancialStatementService::class)->profitAndLoss(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02'));
    expect($report['expenses']['total'])->toBe($operation === 'bill' ? '75.03' : '60.02')
        ->and($report['net_income'])->toBe($operation === 'bill' ? '-75.03' : '-60.02');
})->with(['bill', 'payment', 'partial payments']);

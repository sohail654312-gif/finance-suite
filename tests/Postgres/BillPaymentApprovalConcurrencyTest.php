<?php

declare(strict_types=1);

use App\Exceptions\ApprovalDeniedException;
use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Bill;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalService;
use App\Services\BillPaymentPostingService;
use App\Services\BillPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
});

it('serializes independent payment review and posting against a locked bill', function (string $scenario): void {
    Notification::fake();
    $maker = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($maker);
    $this->actingAs($maker->fresh());
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    setPermissionsTeamId($team->getKey());
    Role::findOrCreate('manager', 'web');
    $checker = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($checker, ['role' => 'accountant']);
    $checker->assignRole('manager');
    $vendor = Vendor::factory()->create(['team_id' => $team->getKey()]);
    $expense = Account::where('team_id', $team->getKey())->where('account_number', 5100)->sole();
    $bill = Bill::factory()->create(['team_id' => $team->getKey(), 'vendor_id' => $vendor->getKey(), 'bill_date' => '2026-06-01',
        'due_date' => '2027-01-01', 'status' => 'open', 'total_amount' => '0.00']);
    $bill->items()->create(['account_id' => $expense->getKey(), 'description' => 'Reviewed supplier service', 'quantity' => 1, 'unit_price' => '60.02']);
    app(BillPostingService::class)->post($bill->refresh());
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'BillPayment', 'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
    $payment = app(BillPaymentPostingService::class)->recordForReview($bill, ['payment_date' => '2026-06-02', 'amount' => '30.01', 'payment_method' => 'cash']);
    $step = $payment->approvalRequest()->firstOrFail()->steps()->firstOrFail();
    $reviewedJournal = null;
    if ($scenario === 'posting') {
        app(ApprovalService::class)->approve($step, $checker);
        ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'JournalEntry', 'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);
        $reviewedJournal = app(BillPaymentPostingService::class)->submitJournalForApproval($payment);
        app(ApprovalService::class)->approve($reviewedJournal->approvalRequest()->firstOrFail()->steps()->firstOrFail(), $checker);
    }
    $worker = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test') { exit(90); }
        Illuminate\Support\Facades\Notification::fake();
        Illuminate\Support\Facades\DB::statement("SET application_name = 'bill_payment_review_race'");
        $operation = $argv[1];
        $payment = App\Models\BillPayment::findOrFail((int) $argv[2]);
        $actor = App\Models\User::findOrFail((int) $argv[4]);
        Illuminate\Support\Facades\Auth::login($actor);
        echo "ready\n"; flush();
        if (trim((string) fgets(STDIN)) !== 'go') { exit(91); }
        try {
            if ($operation === 'approve') {
                app(App\Services\ApprovalService::class)->approve(App\Models\ApprovalStep::findOrFail((int) $argv[3]), $actor);
                echo "approved\n";
            } elseif ($operation === 'edit') {
                $payment->amount = '30.02';
                $payment->save();
                echo "edited\n";
            } else {
                $entry = app(App\Services\BillPaymentPostingService::class)->post($payment);
                echo 'journal='.$entry->getKey()."\n";
            }
        } catch (App\Exceptions\ApprovalDeniedException $exception) {
            echo "denied\n";
        }
        PHP;
    $operations = match ($scenario) {
        'approval' => ['approve', 'approve'], 'editing' => ['approve', 'edit'], 'posting' => ['post', 'post']
    };
    $processes = [];
    $inputs = [];
    try {
        foreach ($operations as $operation) {
            $actor = $operation === 'approve' ? $checker : $maker;
            $process = new Process([PHP_BINARY, '-r', $worker, $operation, (string) $payment->getKey(), (string) $step->getKey(), (string) $actor->getKey()], base_path(), timeout: 45);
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
                $process->getOutput();
                $process->checkTimeout();
            }
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'bill_payment_review_race' AND wait_event_type = 'Lock'");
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
    if ($scenario === 'editing') {
        expect($payment->fresh()->amount)->toBe('30.02');
        expect(fn () => app(BillPaymentPostingService::class)->post($payment))->toThrow(ApprovalDeniedException::class);
        expect(JournalEntry::count())->toBe(1)->and($payment->fresh()->journal_entry_id)->toBeNull();
    } else {
        if ($scenario === 'approval') {
            expect(count(array_filter($outputs, fn (string $output): bool => str_contains($output, "approved\n"))))->toBe(1)
                ->and(count(array_filter($outputs, fn (string $output): bool => str_contains($output, "denied\n"))))->toBe(1);
        } else {
            expect(explode('journal=', $outputs[0])[1])->toBe(explode('journal=', $outputs[1])[1]);
        }
        $entry = app(BillPaymentPostingService::class)->post($payment);
        expect($entry->is_posted)->toBeTrue()->and(JournalEntry::count())->toBe(2)
            ->and($payment->fresh()->requested_by)->toBe($maker->getKey())->and($payment->fresh()->approved_by)->toBe($checker->getKey())
            ->and($payment->approvalRequest()->firstOrFail()->status)->toBe('approved')
            ->and(Account::where('team_id', $team->getKey())->where('account_number', 1000)->sole()->balance)->toBe('-30.01')
            ->and(Account::where('team_id', $team->getKey())->where('account_number', 2000)->sole()->balance)->toBe('30.01');
        if ($reviewedJournal !== null) {
            expect($entry->getKey())->toBe($reviewedJournal->getKey())
                ->and($reviewedJournal->fresh()->approvalRequest()->firstOrFail()->status)->toBe('approved');
        }
    }
})->with(['approval', 'editing', 'posting']);

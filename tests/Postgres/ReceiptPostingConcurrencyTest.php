<?php

declare(strict_types=1);

use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\Payments\Pages\ListPayments;
use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\InvoicePostingService;
use App\Services\NativeControlReconciliationService;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

function waitForReceiptRaceWorker(Process $process, string $marker): string
{
    $deadline = microtime(true) + 20;
    do {
        $output = $process->getOutput();
        if (preg_match($marker, $output, $matches)) {
            return $matches[1];
        }
        $process->checkTimeout();
        usleep(20_000);
    } while ($process->isRunning() && microtime(true) < $deadline);

    throw new RuntimeException('Receipt worker did not reach the expected checkpoint. '.$process->getErrorOutput().' '.$process->getOutput());
}

it('serializes ordinary receipt editing and posting with exact approved and reported amounts', function (string $firstOperation): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(new DateTimeImmutable('2026-11-19T09:00:00Z'));
    $editor = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($editor);
    $editor = $editor->fresh();
    $this->actingAs($editor);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $pkr = Currency::query()->firstOrCreate(['code' => 'PKR'], ['name' => 'Pakistani rupee', 'symbol' => 'Rs']);
    $accounts = Account::query()->where('team_id', $team->getKey());
    (clone $accounts)->update(['currency_id' => $pkr->getKey()]);
    $ar = (clone $accounts)->where('account_number', 1100)->sole();
    $cash = (clone $accounts)->where('account_number', 1000)->sole();

    setPermissionsTeamId($team->getKey());
    Role::findOrCreate('manager', 'web');
    $reviewer = User::factory()->create(['current_team_id' => $team->getKey()]);
    $poster = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach([$poster->getKey(), $reviewer->getKey()], ['role' => 'accountant']);
    $reviewer->assignRole('manager');

    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-11-05', 'due_date' => '2026-11-10', 'total_amount' => '106.17', 'payment_status' => 'pending']);
    $invoiceJournal = app(InvoicePostingService::class)->post($invoice);
    $originalInvoice = $invoiceJournal->fresh()->load('lines')->toArray();
    $payment = $invoice->payments()->create(['team_id' => $team->getKey(), 'payment_date' => '2026-11-18', 'payment_amount' => '29.71']);
    ApprovalRule::create(['team_id' => $team->getKey(), 'approvable_type' => 'JournalEntry',
        'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);

    $source = 'Payment:'.$payment->getKey();
    $drafts = fn () => JournalEntry::query()->where('team_id', $team->getKey())->where('generated_source', $source);
    Livewire::test(ListPayments::class)->callTableAction('submitGeneratedJournal', $payment)->assertHasNoActionErrors();
    $originalDraft = $drafts()->sole();
    $firstRequest = $originalDraft->approvalRequest()->sole();
    $firstStep = $firstRequest->steps()->sole();
    $this->actingAs($reviewer);
    Livewire::test(PendingApprovals::class)->callTableAction('approve', $firstStep)->assertNotified('Step approved');
    $this->actingAs($editor);
    $reviewEvidence = fn (): array => [$firstRequest->fresh()->getRawOriginal(), $firstStep->fresh()->getRawOriginal()];
    $beforeReview = $reviewEvidence();
    $report = fn (string $date): array => app(NativeControlReconciliationService::class)->snapshot($date);
    $beforeReport = $report('2026-11-18');

    $worker = <<<'WORKER'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $db = Illuminate\Support\Facades\DB::connection();
        if (!$app->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'finance_suite_test') {
            exit(90);
        }

        Illuminate\Support\Facades\Http::preventStrayRequests();
        Illuminate\Support\Facades\Notification::fake();
        Illuminate\Support\Carbon::setTestNow('2026-11-19 10:22:00 UTC');
        $operation = $argv[1];
        $payment = App\Models\Payment::findOrFail($argv[2]);
        $actor = App\Models\User::findOrFail($argv[3]);
        $actorWins = $operation === $argv[4];

        Illuminate\Support\Facades\Auth::login($actor);
        Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('app'));
        $page = $operation === 'save'
            ? Livewire\Livewire::test(App\Filament\App\Resources\Payments\Pages\EditPayment::class, ['record' => $payment->getKey()])
                ->assertFormSet(['payment_amount' => '29.71'])
                ->fillForm(['payment_amount' => '41.36'])
            : Livewire\Livewire::test(App\Filament\App\Resources\Payments\Pages\ListPayments::class)
                ->mountTableAction('postToLedger', $payment);
        echo 'ready='.$db->selectOne('select pg_backend_pid() as pid')->pid."\n";
        flush();
        if (trim((string) fgets(STDIN)) !== 'go') {
            exit(91);
        }

        $db->beginTransaction();
        try {
            if ($operation === 'save') {
                $page->call('save');
                if ($actorWins) {
                    $page->assertHasNoFormErrors();
                    $result = 'saved';
                } else {
                    $page->assertForbidden();
                    $result = 'save-denied';
                }
            } else {
                $page->callMountedAction();
                if ($actorWins) {
                    $journalId = $payment->fresh()->journal_entry_id;
                    $page->assertNotified("Posted to ledger (entry {$journalId}).");
                    $result = 'posted';
                } else {
                    $page->assertNotified(Filament\Notifications\Notification::make()->title('Cannot post payment')
                        ->body('Submit the current generated journal for review before posting.')->danger());
                    $result = 'post-denied';
                }
            }
            echo 'result='.$result."\n";
            flush();
            if (trim((string) fgets(STDIN)) !== 'commit') {
                $db->rollBack();
                exit(92);
            }
            $db->commit();
        } catch (Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
        WORKER;

    $order = $firstOperation === 'save' ? ['save', 'post'] : ['post', 'save'];
    $processes = $inputs = $pids = [];
    try {
        foreach ($order as $operation) {
            $actor = $operation === 'save' ? $editor : $poster;
            $process = new Process([PHP_BINARY, '-r', $worker, $operation, (string) $payment->getKey(), (string) $actor->getKey(), $firstOperation], base_path(), timeout: 55);
            $input = new InputStream();
            $process->setInput($input);
            $process->start();
            $processes[] = $process;
            $inputs[] = $input;
        }
        foreach ($processes as $process) {
            $pids[] = (int) waitForReceiptRaceWorker($process, '/ready=(\d+)/');
        }
        expect($pids[0])->not->toBe($pids[1]);

        $inputs[0]->write("go\n");
        $firstResult = waitForReceiptRaceWorker($processes[0], '/result=([a-z-]+)/');
        expect($firstResult)->toBe($firstOperation === 'save' ? 'saved' : 'posted');
        expect($payment->fresh()->payment_amount)->toBe('29.71')->and($payment->fresh()->journal_entry_id)->toBeNull();

        $inputs[1]->write("go\n");
        $deadline = microtime(true) + 10;
        do {
            $waiting = DB::selectOne('select cast(? as integer) = any(pg_blocking_pids(cast(? as integer))) as blocked', $pids)->blocked;
            if ($waiting) {
                break;
            }
            if (! $processes[1]->isRunning()) {
                throw new RuntimeException('Second receipt action exited before blocking. '.$processes[1]->getErrorOutput().' '.$processes[1]->getOutput());
            }
            $processes[1]->checkTimeout();
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $states = DB::select('select pid, state, wait_event_type, wait_event, pg_blocking_pids(pid)::text as blockers from pg_stat_activity where pid in (?, ?) order by pid', $pids);
        expect((bool) $waiting)->toBeTrue(json_encode($states, JSON_THROW_ON_ERROR));

        $inputs[0]->write("commit\n");
        $inputs[0]->close();
        expect($processes[0]->wait())->toBe(0, $processes[0]->getErrorOutput());
        $secondResult = waitForReceiptRaceWorker($processes[1], '/result=([a-z-]+)/');
        expect($secondResult)->toBe($firstOperation === 'save' ? 'post-denied' : 'save-denied');
        $inputs[1]->write("commit\n");
        $inputs[1]->close();
        expect($processes[1]->wait())->toBe(0, $processes[1]->getErrorOutput());
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    $finalAmount = '29.71';
    $finalDraft = $originalDraft;
    if ($firstOperation === 'save') {
        expect($payment->fresh()->payment_amount)->toBe('41.36')->and($payment->fresh()->journal_entry_id)->toBeNull()
            ->and($drafts()->count())->toBe(1)->and($originalDraft->fresh()->is_posted)->toBeFalse()
            ->and($report('2026-11-18'))->toBe($beforeReport)
            ->and($cash->fresh()->balance)->toBe('0.00')->and($ar->fresh()->balance)->toBe('106.17');
        Livewire::test(ListPayments::class)->callTableAction('submitGeneratedJournal', $payment->fresh())->assertHasNoActionErrors();
        $finalDraft = $drafts()->whereKeyNot($originalDraft->getKey())->sole();
        $newRequest = $finalDraft->approvalRequest()->sole();
        $newStep = $newRequest->steps()->sole();
        $this->actingAs($reviewer);
        Livewire::test(PendingApprovals::class)->callTableAction('approve', $newStep)->assertNotified('Step approved');
        expect($newStep->fresh()->decided_by)->toBe($reviewer->getKey());
        $finalAmount = '41.36';
        $this->actingAs($poster);
        Livewire::test(ListPayments::class)->callTableAction('postToLedger', $payment->fresh())->assertNotified('Posted to ledger (entry '.$finalDraft->getKey().').');
        $this->actingAs($editor);
    }

    $receipt = $payment->fresh();
    $journal = $receipt->journalEntry;
    $remaining = bcsub('106.17', $finalAmount, 2);
    expect($reviewEvidence())->toBe($beforeReview)->and($receipt->payment_amount)->toBe($finalAmount)
        ->and($receipt->invoice_id)->toBe($invoice->getKey())->and($receipt->journal_entry_id)->toBe($finalDraft->getKey())
        ->and($drafts()->where('is_posted', true)->count())->toBe(1)
        ->and($invoiceJournal->fresh()->load('lines')->toArray())->toBe($originalInvoice)
        ->and($invoice->fresh()->payment_status)->toBe('partial')
        ->and($journal->entry_date->toDateString())->toBe('2026-11-18')->and($journal->posted_at->toDateString())->toBe('2026-11-19')
        ->and($journal->approvalRequest()->sole()->approved_amount)->toBe($finalAmount)
        ->and($journal->isBalanced())->toBeTrue()->and($journal->lines()->count())->toBe(2)
        ->and($journal->lines()->where('account_id', $cash->getKey())->sole()->debit_amount)->toBe($finalAmount)
        ->and($journal->lines()->where('account_id', $ar->getKey())->sole()->credit_amount)->toBe($finalAmount)
        ->and($cash->fresh()->balance)->toBe($finalAmount)->and($ar->fresh()->balance)->toBe($remaining);
    $dated = $report('2026-11-18');
    expect($dated['receivables']['posted_source_balance'])->toBe($remaining)
        ->and($dated['receivables']['ledger_balance'])->toBe($remaining)
        ->and($dated['receivables']['variance'])->toBe('0.00')
        ->and($dated['cash_ledger_balance'])->toBe($finalAmount)
        ->and($report('2026-11-17')['cash_ledger_balance'])->toBe('0.00')
        ->and($report('2026-11-17')['receivables']['ledger_balance'])->toBe('106.17')
        ->and(app(PaymentPostingService::class)->post($receipt)->getKey())->toBe($journal->getKey())
        ->and($report('2026-11-18'))->toBe($dated);
})->with(['save first' => 'save', 'post first' => 'post']);

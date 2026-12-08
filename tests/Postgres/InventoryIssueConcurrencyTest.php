<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\DB;
use Liberu\Accounting\InventoryAccounting\Actions\CreateInventoryItem;
use Liberu\Accounting\InventoryAccounting\Actions\IssueInventory;
use Liberu\Accounting\InventoryAccounting\Actions\ReceiveInventory;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('serializes competing ordinary issues against the same PostgreSQL cost layer', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test')
        ->and(config('database.connections.pgsql.host'))->toBe('127.0.0.1');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);

    $team = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $item = app(CreateInventoryItem::class)->handle([
        'team_id' => $team->getKey(), 'item_ref' => 'synthetic-competing-issue', 'description' => 'Synthetic stock',
        'warehouse_ref' => 'LOCAL', 'currency' => 'PKR', 'valuation_method' => 'fifo',
    ]);
    $layer = app(ReceiveInventory::class)->handle($item, [
        'movement_ref' => 'synthetic-receipt', 'quantity' => 4, 'unit_cost' => '6.11',
        'source_ref' => 'synthetic-purchase',
    ]);

    $worker = <<<'WORKER'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (! $app->environment('testing') || Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql'
            || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'finance_suite_test'
            || config('database.connections.pgsql.host') !== '127.0.0.1') {
            exit(90);
        }
        Illuminate\Support\Facades\DB::statement("SET application_name = 'inventory_issue_acceptance'");
        $item = Liberu\Accounting\InventoryAccounting\Models\InventoryItem::findOrFail((int) $argv[1]);
        try {
            app(Liberu\Accounting\InventoryAccounting\Actions\IssueInventory::class)->handle($item, [
                'movement_ref' => 'synthetic-issue-b', 'quantity' => 3, 'source_ref' => 'synthetic-sale-b',
            ]);
            exit(91);
        } catch (Liberu\Accounting\InventoryAccounting\Exceptions\InvalidInventory $e) {
            fwrite(STDOUT, $e->getMessage());
        }
        WORKER;
    $process = new Process([PHP_BINARY, '-r', $worker, (string) $item->getKey()], base_path(), timeout: 30);

    try {
        DB::beginTransaction();
        $layer->newQuery()->lockForUpdate()->findOrFail($layer->getKey());
        $process->start();
        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiter = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'inventory_issue_acceptance' AND wait_event_type = 'Lock'");
            if ((int) $waiter->total === 1) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline && $process->isRunning());
        expect((int) $waiter->total)->toBe(1);

        $cost = app(IssueInventory::class)->handle($item->refresh(), [
            'movement_ref' => 'synthetic-issue-a', 'quantity' => 3, 'source_ref' => 'synthetic-sale-a',
        ]);
        DB::commit();
        $process->wait();
        expect($cost)->toBe(18.33)
            ->and($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($process->getOutput())->toBe('Cost layers cannot satisfy the issue.');
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop();
        }
    }

    expect($item->fresh()->quantity_on_hand)->toBe('1.0000')
        ->and($item->fresh()->inventory_value)->toBe('6.11')
        ->and($layer->fresh()->quantity_remaining)->toBe('1.0000')
        ->and($item->movements()->orderBy('id')->pluck('movement_ref')->all())->toBe(['synthetic-receipt', 'synthetic-issue-a']);
});

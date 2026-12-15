<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\ReleaseCandidateLifecycle;
use Tests\TestCase;

uses(TestCase::class);

it('replays and restores from a PostgreSQL dump the same native PKR lifecycle and independent reports', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test')
        ->and(DB::selectOne('select host(inet_server_addr()) as address')->address)->toBe('127.0.0.1');
    $connection = config('database.connections.pgsql');
    $control = DB::connection()->getDatabaseName();
    $run = bin2hex(random_bytes(4));
    $source = 'finance_pilot_source_'.$run;
    $restored = 'finance_pilot_restored_'.$run;
    $created = [];
    $archive = tempnam(sys_get_temp_dir(), 'finance-pilot-');
    if ($archive === false) {
        throw new RuntimeException('Unable to create a disposable synthetic pilot archive.');
    }
    $switch = function (string $database): void {
        config(['database.connections.pgsql.database' => $database]);
        DB::purge('pgsql');
        expect(DB::selectOne('select current_database() as name')->name)->toBe($database);
    };
    $options = ['PGHOST' => (string) $connection['host'], 'PGPORT' => (string) $connection['port'],
        'PGUSER' => (string) $connection['username'], 'PGPASSWORD' => (string) $connection['password']];

    try {
        foreach ([$source, $restored] as $database) {
            DB::statement('create database "'.$database.'"');
            $created[] = $database;
        }
        $switch($source);
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $ids = ReleaseCandidateLifecycle::run($this);
        $before = ReleaseCandidateLifecycle::restoredEvidence($this, $ids);
        foreach ($before['digests'] as $digest) {
            expect($digest['count'])->toBeGreaterThan(0);
        }
        expect($before['bank']['ledger']['closing'])->toBe('108799.93')
            ->and($before['bank']['residual_variance'])->toBe('0.00')
            ->and($before['controls']['receivables']['ledger_balance'])->toBe('10000.15')
            ->and($before['controls']['payables']['ledger_balance'])->toBe('69999.83')
            ->and($before['links']['recorder'])->not->toBe($before['links']['reviewer']);

        (new Process(['pg_dump', '--format=custom', '--no-owner', '--no-privileges', '--file='.$archive, $source],
            env: $options, timeout: 90))->mustRun();
        $start = hrtime(true);
        (new Process(['pg_restore', '--exit-on-error', '--no-owner', '--no-privileges', '--dbname='.$restored, $archive],
            env: $options, timeout: 90))->mustRun();
        $seconds = (hrtime(true) - $start) / 1e9;

        $switch($restored);
        expect(ReleaseCandidateLifecycle::restoredEvidence($this, $ids))->toBe($before);
        fwrite(STDOUT, sprintf("Synthetic PKR restore: %.3f s; %d row-digested tables; identical linked reports.\n", $seconds, count($before['digests'])));
    } finally {
        $switch($control);
        foreach ($created as $database) {
            DB::statement('drop database "'.$database.'"');
        }
        unlink($archive);
    }
});

<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Support\ComparativeStatementFixture;
use Tests\Support\ComparativeStatementReplay;
use Tests\TestCase;

uses(TestCase::class);

it('replays comparative reports and drill-through from an isolated physically restored PostgreSQL database', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-01-31T09:00:00Z'));

    $connection = config('database.connections.pgsql');
    $control = DB::connection()->getDatabaseName();
    $run = bin2hex(random_bytes(4));
    $source = 'finance_comparative_source_'.$run;
    $restored = 'finance_comparative_restored_'.$run;
    $created = [];
    $archive = tempnam(sys_get_temp_dir(), 'finance-comparative-');
    if ($archive === false) {
        throw new RuntimeException('Unable to create the disposable restore archive.');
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
        $fixture = new ComparativeStatementFixture(User::factory()->create());
        $ids = [$fixture->book->getKey(), $fixture->revenue->getKey(), $fixture->expense->getKey()];
        $readerId = $fixture->reader->getKey();
        $sourceDigests = ComparativeStatementReplay::digests();
        foreach ($sourceDigests as [$rows]) {
            expect($rows)->toBeGreaterThan(0);
        }
        $before = ComparativeStatementReplay::run($this, $fixture->reader, ...$ids);
        expect(ComparativeStatementReplay::digests())->toBe($sourceDigests);

        (new Process(['pg_dump', '--format=custom', '--no-owner', '--no-privileges', '--file='.$archive, $source],
            env: $options, timeout: 90))->mustRun();
        (new Process(['pg_restore', '--exit-on-error', '--no-owner', '--no-privileges', '--dbname='.$restored, $archive],
            env: $options, timeout: 90))->mustRun();

        $switch($restored);
        expect(ComparativeStatementReplay::digests())->toBe($sourceDigests);
        $after = ComparativeStatementReplay::run($this, User::findOrFail($readerId), ...$ids);
        expect($after)->toBe($before)->and(ComparativeStatementReplay::digests())->toBe($sourceDigests);
    } finally {
        $switch($control);
        foreach ($created as $database) {
            DB::statement('drop database "'.$database.'"');
        }
        unlink($archive);
    }
});

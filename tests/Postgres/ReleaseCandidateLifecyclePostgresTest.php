<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\ReleaseCandidateLifecycle;
use Tests\TestCase;

uses(TestCase::class);

it('persists the complete native PKR lifecycle for a disposable PostgreSQL restore', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test')
        ->and(DB::selectOne('select host(inet_server_addr()) as address')->address)->toBe('127.0.0.1');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);

    ReleaseCandidateLifecycle::run($this);
});

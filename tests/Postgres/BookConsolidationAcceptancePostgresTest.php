<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\BookConsolidationAcceptance;
use Tests\TestCase;

uses(TestCase::class);

it('retains the integrated same-currency consolidation and its evidence in disposable PostgreSQL', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test')
        ->and(DB::selectOne('select host(inet_server_addr()) as address')->address)->toBe('127.0.0.1');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);

    BookConsolidationAcceptance::run($this);
});

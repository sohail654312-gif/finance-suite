<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\YearEndAcceptance;
use Tests\TestCase;

uses(TestCase::class);

it('runs the same PKR year-end fixture on disposable PostgreSQL and retains its audit records for restore', function (): void {
    expect(app()->environment())->toBe('testing')->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('finance_suite_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);

    YearEndAcceptance::run($this);
});

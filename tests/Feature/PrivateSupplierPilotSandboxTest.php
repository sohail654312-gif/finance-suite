<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('checks the supplier pilot in scratch even when a caller is configured for live services', function (): void {
    $process = new Process(['bash', 'scripts/supplier-payables-demo.sh', '--check'], base_path(), [
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'true',
        'FINANCE_SUITE_DEMO' => 'false',
        'DB_CONNECTION' => 'pgsql',
        'DB_URL' => 'postgresql://127.0.0.1:1/do-not-use',
        'MAIL_MAILER' => 'smtp',
        'QUEUE_CONNECTION' => 'database',
        'BROADCAST_DRIVER' => 'reverb',
    ], timeout: 70);
    $process->mustRun();
    $lines = preg_split('/\R/', trim($process->getOutput()));
    $state = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    expect($state)->toBe([
        'demo_mode' => true,
        'database' => 'disposable sqlite',
        'mail' => 'array',
        'queue' => 'sync',
        'broadcasting' => 'null',
        'synthetic_users' => 3,
    ])->and($process->getOutput())->not->toContain('One-run synthetic password');
});

it('refuses to bootstrap a supplier pilot when its isolated environment is absent', function (): void {
    $process = new Process([PHP_BINARY, 'scripts/supplier-payables-pilot.php', '--check'], base_path(), [
        'FINANCE_PILOT_SANDBOX' => false,
    ], timeout: 15);
    $process->run();
    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput().$process->getOutput())->toContain('requires its isolated scratch environment');
});

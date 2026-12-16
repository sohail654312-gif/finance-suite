<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

it('publishes both supported version aliases from the real image metadata step', function (): void {
    $workflow = Yaml::parseFile(base_path('.github/workflows/docker.yml'));
    $step = collect($workflow['jobs']['build']['steps'])->firstWhere('name', 'Extract image metadata');
    $output = tempnam(sys_get_temp_dir(), 'finance-image-');
    try {
        $process = new Process(['bash', '-c', $step['run']], base_path(), [
            'EVENT_NAME' => 'push', 'PR_NUMBER' => '', 'REF_NAME' => 'v1.2.3', 'REF_TYPE' => 'tag',
            'GITHUB_REPOSITORY' => 'Synthetic/Finance-Suite', 'GITHUB_OUTPUT' => $output,
        ]);
        $process->mustRun();
        expect(file_get_contents($output))->toContain('ghcr.io/synthetic/finance-suite:v1.2.3')
            ->toContain('ghcr.io/synthetic/finance-suite:1.2.3');
    } finally {
        unlink($output);
    }
});

it('renders the selected release without applying example secrets and fails closed on deployment errors', function (string $renderFailure, string $waitFailure, int $exitCode): void {
    $directory = sys_get_temp_dir().'/finance-deploy-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $mock = $directory.'/kubectl';
    $manifest = $directory.'/manifest.yaml';
    $commands = $directory.'/commands.txt';
    $lookup = new Process(['bash', '-c', 'command -v kubectl'], base_path());
    $lookup->mustRun();
    file_put_contents($mock, <<<'BASH'
        #!/usr/bin/env bash
        set -euo pipefail
        printf '%s\n' "$*" >> "$CAPTURE_COMMANDS"
        case "$1" in
          create) printf 'kind: List\nitems: []\n' ;;
          kustomize)
            if [ "$FAIL_RENDER" = '1' ]; then exit 42; fi
            "$REAL_KUBECTL" "$@" ;;
          apply) cat >> "$CAPTURE_MANIFEST" ;;
          wait) exit "$FAIL_WAIT" ;;
          *) exit 87 ;;
        esac
        BASH
    );
    chmod($mock, 0700);
    try {
        $process = new Process(['bash', base_path('k8s/deploy.sh')], base_path(), [
            'PATH' => $directory.PATH_SEPARATOR.getenv('PATH'),
            'REAL_KUBECTL' => trim($lookup->getOutput()),
            'CAPTURE_COMMANDS' => $commands, 'CAPTURE_MANIFEST' => $manifest,
            'FAIL_RENDER' => $renderFailure, 'FAIL_WAIT' => $waitFailure,
            'ENVIRONMENT' => 'production', 'IMAGE_TAG' => 'v1.2.3',
            'IMAGE_REPOSITORY' => 'ghcr.io/synthetic/finance-suite',
            'APP_KEY' => 'synthetic-test-key', 'DB_PASSWORD' => 'synthetic-test-password',
            'DB_ROOT_PASSWORD' => 'synthetic-test-root-password',
        ]);
        $process->run();
        expect($process->getExitCode())->toBe($exitCode, $process->getErrorOutput());
        expect(file_get_contents($commands))->toContain('create secret generic accounting-erp-secrets');
        if ($renderFailure === '0') {
            expect(file_get_contents($manifest))->toContain('image: ghcr.io/synthetic/finance-suite:v1.2.3')
                ->not->toContain('image: ghcr.io/liberusoftware/accounting-erp-laravel:')
                ->not->toContain('kind: Secret')
                ->not->toContain('REPLACE_WITH_');
        }
        if ($exitCode === 0) {
            expect($process->getOutput())->toContain('Deployment complete!');
        } else {
            expect($process->getOutput())->not->toContain('Deployment complete!');
        }
    } finally {
        foreach ([$mock, $manifest, $commands] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($directory);
    }
})->with([
    'successful synthetic deployment' => ['0', '0', 0],
    'manifest render failure' => ['1', '0', 42],
    'rollout readiness failure' => ['0', '43', 43],
]);

it('packages the fresh frontend and routes private Compose traffic to the Octane listener', function (): void {
    $recipe = (string) file_get_contents(base_path('Dockerfile'));
    $ignore = (string) file_get_contents(base_path('.dockerignore'));
    $octane = (string) file_get_contents(base_path('.docker/octane/RoadRunner/supervisord.roadrunner.conf'));
    $compose = Yaml::parseFile(base_path('docker-compose.yml'));

    expect($recipe)->toContain('AS frontend-assets', 'RUN npm ci', 'RUN npm run build',
        '--from=frontend-assets /app/public/build ./public/build', 'php scripts/verify-frontend-artifacts.php')
        ->and($ignore)->toContain('public/build/')
        ->and($octane)->toContain('--port=8000')
        ->and($compose['services']['app']['ports'][0])->toBe('${APP_BIND_ADDRESS:-127.0.0.1}:${APP_PORT:-8000}:8000')
        ->and($compose['services']['mysql']['ports'][0])->toStartWith('127.0.0.1:')
        ->and($compose['services']['redis']['ports'][0])->toStartWith('127.0.0.1:');
});

it('keeps the exact 100 percent release gate when using parallel PCOV', function (): void {
    $workflow = Yaml::parseFile(base_path('.github/workflows/release-remediation.yml'));
    $steps = collect($workflow['jobs']['full']['steps']);
    $setup = $steps->first(fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php'));
    $test = $steps->firstWhere('id', 'full_tests');
    $independent = $steps->firstWhere('name', 'Independent host coverage verification');
    $docker = collect($workflow['jobs']['container']['steps'])->firstWhere('name', 'Verify the built image contains the locked browser assets');

    expect($setup['with']['coverage'])->toBe('pcov')
        ->and($setup['with']['ini-values'])->toContain('pcov.enabled=1', '/app')
        ->and($test['run'])->toContain('--parallel', '--min=100', '--coverage-clover=coverage.xml')
        ->and($independent['run'])->toBe('php scripts/verify-host-coverage.php coverage.xml')
        ->and($docker['run'])->toContain('--rm', '--network none', 'scripts/verify-frontend-artifacts.php');
});

it('includes a pinned RoadRunner and checks the built image startup with the network off', function (): void {
    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
    $rr = Yaml::parseFile(base_path('.docker/octane/RoadRunner/rr.yaml'));
    $ini = (string) file_get_contents(base_path('.docker/php.ini'));
    $workflow = Yaml::parseFile(base_path('.github/workflows/release-remediation.yml'));
    $functional = collect($workflow['jobs']['container']['steps'])
        ->firstWhere('name', 'Boot the exact image and check HTTP readiness without network access');

    expect($dockerfile)->toContain('ghcr.io/roadrunner-server/roadrunner:2025.1.15@sha256:',
        '--from=roadrunner-binary /usr/bin/rr ./rr', 'RoadRunner/rr.yaml ./.rr.yaml', 'chmod 0700 /tmp/opcache-file-cache')
        ->and($ini)->toContain('opcache.file_cache = /tmp/opcache-file-cache', 'register_argc_argv = 1')
        ->and($rr['http']['address'])->toBe('0.0.0.0:8000')
        ->and($rr['rpc']['listen'])->toBe('tcp://127.0.0.1:6001')
        ->and($functional['run'])->toContain('--network none', 'scripts/verify-container-startup.sh');
});

it('completes the actual staging framework cache warmup with optional view directories absent', function (): void {
    $scratch = sys_get_temp_dir().'/finance-cache-contract-'.bin2hex(random_bytes(8));
    mkdir($scratch, 0700);
    mkdir($scratch.'/views', 0700);
    try {
        $process = new Process([PHP_BINARY, base_path('artisan'), 'optimize', '--no-interaction'], base_path(), [
            'APP_ENV' => 'staging',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'APP_CONFIG_CACHE' => $scratch.'/config.php',
            'APP_EVENTS_CACHE' => $scratch.'/events.php',
            'APP_ROUTES_CACHE' => $scratch.'/routes.php',
            'APP_PACKAGES_CACHE' => $scratch.'/packages.php',
            'APP_SERVICES_CACHE' => $scratch.'/services.php',
            'VIEW_COMPILED_PATH' => $scratch.'/views',
        ]);
        $process->mustRun();
        expect(is_file($scratch.'/config.php'))->toBeTrue()
            ->and(is_file($scratch.'/routes.php'))->toBeTrue()
            ->and(glob($scratch.'/views/*.php'))->not->toBeEmpty();
    } finally {
        File::deleteDirectory($scratch);
    }
});

it('provides the actual Supervisor profile with its included base config', function (): void {
    $recipe = (string) file_get_contents(base_path('Dockerfile'));
    $base = (string) file_get_contents(base_path('.docker/supervisord.conf'));
    $rr = (string) file_get_contents(base_path('.docker/octane/RoadRunner/supervisord.roadrunner.conf'));
    $probe = (string) file_get_contents(base_path('scripts/verify-container-startup.sh'));

    expect($recipe)->toContain('.docker/supervisord.conf /etc/supervisord.conf')
        ->and($base)->toContain('[supervisord]', 'nodaemon = true', 'pidfile = /var/run/supervisor/supervisord.pid')
        ->and($rr)->toContain('files = /etc/supervisord.conf')->not->toContain('supervisord.services.conf')
        ->and($probe)->toContain('start-container', 'http://127.0.0.1:8000/up');
});

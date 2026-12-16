<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

it('requires a fresh exact coverage report before inspecting deployment manifests', function (string $scenario, int $expected): void {
    $fs = new Filesystem();
    $sandbox = sys_get_temp_dir().'/release-gate-'.bin2hex(random_bytes(8));
    $fs->ensureDirectoryExists($sandbox.'/scripts');
    $fs->ensureDirectoryExists($sandbox.'/bin');
    $fs->ensureDirectoryExists($sandbox.'/vendor/bin');
    try {
        foreach (['verify-release', 'verify-host-coverage.php'] as $file) {
            $fs->copy(base_path('scripts/'.$file), $sandbox.'/scripts/'.$file);
        }
        $fixture = <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
tool="${0##*/}"
case "$tool" in
    git)
        if [[ "$1" == rev-parse ]]; then printf '%s\n' "$PWD"; fi
        ;;
    php)
        if [[ "$1" == scripts/verify-host-coverage.php ]]; then
            exec "$PHP_FOR_VERIFIER" "$@"
        fi
        if [[ "$1" == artisan && "$2" == test && "$SCENARIO" != absent ]]; then
            for arg in "$@"; do
                if [[ "$arg" == --coverage-clover=* ]]; then
                    n=100000
                    if [[ "$SCENARIO" == rounded ]]; then n=99999; fi
                    printf '<coverage><project><file name="app/Example.php"><metrics statements="100000" coveredstatements="%s"/></file><metrics statements="100000" coveredstatements="%s"/></project></coverage>\n' "$n" "$n" >"${arg#*=}"
                fi
            done
        fi
        ;;
    docker|kubectl) printf '%s\n' "$tool" >>"$PWD/deployment-checks";;
esac
SH;
        foreach (['git', 'php', 'composer', 'npm', 'docker', 'kubectl'] as $command) {
            $path = $sandbox.'/bin/'.$command;
            file_put_contents($path, $fixture);
            chmod($path, 0700);
        }
        foreach (['pint', 'phpstan'] as $command) {
            $path = $sandbox.'/vendor/bin/'.$command;
            file_put_contents($path, "#!/usr/bin/env bash\nexit 0\n");
            chmod($path, 0700);
        }
        file_put_contents($sandbox.'/coverage.xml', '<coverage><project><metrics statements="10" coveredstatements="10"/></project></coverage>');
        $process = new Process(['bash', 'scripts/verify-release'], $sandbox, [
            'PATH' => $sandbox.'/bin:'.getenv('PATH'), 'PHP_FOR_VERIFIER' => PHP_BINARY, 'SCENARIO' => $scenario,
        ], timeout: 20);
        $process->run();

        expect($process->getExitCode())->toBe($expected)
            ->and(is_file($sandbox.'/deployment-checks'))->toBe($expected === 0)
            ->and(str_contains($process->getOutput(), 'Release verification passed.'))->toBe($expected === 0)
            ->and(file_get_contents($sandbox.'/coverage.xml'))->toContain('statements="10"');
    } finally {
        $fs->deleteDirectory($sandbox);
    }
})->with([
    'fresh complete report' => ['complete', 0],
    'one line missing despite rounding' => ['rounded', 1],
    'missing despite a stale report' => ['absent', 1],
]);

<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArgvInput;
use Tests\Support\SupplierPayablesDemo;

$root = dirname(__DIR__);
$sandbox = realpath((string) getenv('FINANCE_PILOT_SANDBOX'));
if ($sandbox === false || realpath($sandbox.'/environment') !== $sandbox.'/environment'
    || glob($sandbox.'/environment/.env*') !== []
    || preg_match('~\Ahttp://127\.0\.0\.1:[0-9]{4,5}\z~', (string) getenv('APP_URL')) !== 1
    || getenv('APP_ENV') !== 'testing' || getenv('FINANCE_SUITE_DEMO') !== 'true'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== $sandbox.'/demo.sqlite'
    || realpath($sandbox.'/demo.sqlite') !== $sandbox.'/demo.sqlite'
    || getenv('APP_CONFIG_CACHE') !== $sandbox.'/config.php' || is_file($sandbox.'/config.php')) {
    throw new RuntimeException('The supplier pilot requires its isolated scratch environment.');
}

if (PHP_SAPI === 'cli-server') {
    define('LARAVEL_START', microtime(true));
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $file = is_string($path) ? realpath($root.'/public/'.ltrim(rawurldecode($path), '/')) : false;
    if ($file !== false && str_starts_with($file, $root.'/public/') && is_file($file)
        && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)),
            ['css', 'js', 'map', 'json', 'woff', 'woff2', 'ttf', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'txt'], true)) {
        return false;
    }
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
// Set this before either HTTP or console bootstrap: an existing .env or
// .env.testing in the checkout must not supply real provider credentials.
$app->useEnvironmentPath($sandbox.'/environment');
$app->booted(static function () use ($app, $sandbox): void {
    $config = $app->make('config');
    if ($config->get('finance-suite.demo') !== true
        || $config->get('database.default') !== 'sqlite'
        || $config->get('database.connections.sqlite.database') !== $sandbox.'/demo.sqlite'
        || $config->get('mail.default') !== 'array'
        || $config->get('queue.default') !== 'sync'
        || $config->get('broadcasting.default') !== 'null') {
        throw new RuntimeException('The supplier pilot refused a non-isolated runtime.');
    }

    // In APP_ENV=testing Livewire selects this disk even on real HTTP uploads.
    // Unlike the test harness, the browser has no Storage::fake() setup.
    $config->set('filesystems.disks.tmp-for-tests', [
        'driver' => 'local',
        'root' => $sandbox.'/storage/app/pilot-uploads',
        'throw' => true,
    ]);
});

if (PHP_SAPI === 'cli-server') {
    $app->handleRequest(Request::capture());

    return;
}

if (in_array($argv[1] ?? '', ['--seed', '--check'], true)) {
    $app->make(Kernel::class)->bootstrap();
    if (($argv[1] ?? '') === '--seed') {
        SupplierPayablesDemo::seed(getenv('SUPPLIER_DEMO_PASSWORD'));

        return;
    }

    $expected = ['ap-preparer@example.test', 'ap-reviewer@example.test', 'ap-foreign@example.test'];
    $count = User::query()->whereIn('email', $expected)->count();
    if ($count !== count($expected) || User::query()->count() !== $count) {
        throw new RuntimeException('The supplier pilot did not have exactly the expected synthetic users.');
    }

    echo json_encode(['demo_mode' => true, 'database' => 'disposable sqlite', 'mail' => 'array',
        'queue' => 'sync', 'broadcasting' => 'null', 'synthetic_users' => $count], JSON_THROW_ON_ERROR).PHP_EOL;

    return;
}

if (($argv[1] ?? '') !== 'migrate') {
    throw new RuntimeException('Unknown supplier pilot command.');
}

exit($app->handleCommand(new ArgvInput($argv)));

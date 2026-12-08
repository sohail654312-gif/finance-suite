#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

port="${1:-8177}"
if [[ ! "$port" =~ ^[0-9]{4,5}$ ]] || (( 10#$port < 1024 || 10#$port > 65535 )); then
    printf '%s\n' 'Use an unprivileged local TCP port.' >&2
    exit 2
fi

sandbox="$(mktemp -d)"
trap 'rm -rf -- "$sandbox"' EXIT
mkdir -p "$sandbox/storage/framework/"{cache/data,sessions,views} "$sandbox/storage/logs"
touch "$sandbox/demo.sqlite"

app_key="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
demo_password="$(php -r 'echo bin2hex(random_bytes(18));')"
sandbox_env=(
    env -i "PATH=$PATH" "PHPRC=${PHPRC:-}" "LD_LIBRARY_PATH=${LD_LIBRARY_PATH:-}"
    APP_ENV=testing "APP_KEY=$app_key" "APP_URL=http://127.0.0.1:$port"
    APP_DEBUG=false "APP_CONFIG_CACHE=$sandbox/config.php" "APP_ROUTES_CACHE=$sandbox/routes.php"
    "LARAVEL_STORAGE_PATH=$sandbox/storage" "VIEW_COMPILED_PATH=$sandbox/storage/framework/views"
    DB_CONNECTION=sqlite "DB_DATABASE=$sandbox/demo.sqlite" DB_URL=
    CACHE_STORE=array SESSION_DRIVER=file SESSION_DOMAIN= SESSION_SECURE_COOKIE=false
    QUEUE_CONNECTION=sync MAIL_MAILER=array ACCOUNTING_REPORTING_CURRENCY=PKR
    FINANCE_SUITE_ACCOUNTING_SETUP=true XDEBUG_MODE=off
)

"${sandbox_env[@]}" php artisan migrate --quiet --no-interaction
"${sandbox_env[@]}" "SUPPLIER_DEMO_PASSWORD=$demo_password" php <<'PHP'
<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Tests\Support\SupplierPayablesDemo::seed(getenv('SUPPLIER_DEMO_PASSWORD'));
PHP

printf '\n%s\n' "Synthetic demo at http://127.0.0.1:$port/app/bills"
printf '%s\n' 'Use ap-preparer@example.test, ap-reviewer@example.test or ap-foreign@example.test.'
printf '%s\n\n' "One-run synthetic password: $demo_password"
"${sandbox_env[@]}" php -S "127.0.0.1:$port" -t public

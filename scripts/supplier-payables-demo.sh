#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

check=false
if [[ "${1:-}" == --check ]]; then
    check=true
    shift
fi
port="${1:-8177}"
if (( $# > 1 )) || [[ ! "$port" =~ ^[0-9]{4,5}$ ]] || (( 10#$port < 1024 || 10#$port > 65535 )); then
    printf '%s\n' 'Use an unprivileged local TCP port.' >&2
    exit 2
fi

sandbox="$(mktemp -d)"
server_pid=
cleanup() {
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    rm -rf -- "$sandbox"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
mkdir -p "$sandbox/storage/framework/"{cache/data,sessions,views} "$sandbox/storage/logs" "$sandbox/environment" "$sandbox/php-uploads"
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
    QUEUE_CONNECTION=sync MAIL_MAILER=array 'BROADCAST_DRIVER="null"' 'BROADCAST_CONNECTION="null"'
    ACCOUNTING_REPORTING_CURRENCY=PKR
    "APP_PACKAGES_CACHE=$sandbox/packages.php" "APP_SERVICES_CACHE=$sandbox/services.php"
    "APP_EVENTS_CACHE=$sandbox/events.php"
    FINANCE_SUITE_ACCOUNTING_SETUP=true FINANCE_SUITE_DEMO=true FINANCE_SUITE_REQUIRE_SUPPLIER_PAYMENT_REVIEW=true
    TELESCOPE_ENABLED=false PULSE_ENABLED=false
    "FINANCE_PILOT_SANDBOX=$sandbox" XDEBUG_MODE=off
)

"${sandbox_env[@]}" php scripts/supplier-payables-pilot.php migrate --quiet --no-interaction
"${sandbox_env[@]}" "SUPPLIER_DEMO_PASSWORD=$demo_password" php scripts/supplier-payables-pilot.php --seed
if "$check"; then
    "${sandbox_env[@]}" php scripts/supplier-payables-pilot.php --check
    exit
fi

printf '\n%s\n' "Synthetic demo at http://127.0.0.1:$port/app"
printf '%s\n' 'Use ap-preparer@example.test, ap-reviewer@example.test or ap-foreign@example.test.'
printf '%s\n\n' "One-run synthetic password: $demo_password"
# Defense in depth for this loopback program, not a substitute for host isolation.
"${sandbox_env[@]}" php -d allow_url_fopen=0 -d "upload_tmp_dir=$sandbox/php-uploads" \
    -d upload_max_filesize=5M -d post_max_size=6M \
    -d disable_functions=fsockopen,pfsockopen,stream_socket_client,stream_socket_sendto,socket_create,socket_connect,curl_init,curl_exec,curl_multi_exec,exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec \
    -S "127.0.0.1:$port" -t public scripts/supplier-payables-pilot.php &
server_pid=$!
wait "$server_pid"

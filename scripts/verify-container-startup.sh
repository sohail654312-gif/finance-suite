#!/bin/sh
set -eu

cd "$(dirname "$0")/.."
test -x ./rr
test -s ./.rr.yaml
./rr --version

export APP_ENV=production APP_DEBUG=false
export APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"
export APP_URL=http://127.0.0.1:18000
export FINANCE_SUITE_DEMO=true
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=15439 DB_DATABASE=finance_suite_smoke DB_USERNAME=finance_smoke DB_PASSWORD= DB_URL=
export CACHE_STORE=array SESSION_DRIVER=file QUEUE_CONNECTION=sync MAIL_MAILER=array
export TELESCOPE_ENABLED=false PULSE_ENABLED=false
export BROADCAST_DRIVER='"null"' BROADCAST_CONNECTION='"null"'
umask 077
scratch="$(mktemp -d)"
pid=''
cleanup() {
    if [ -n "$pid" ]; then
        kill "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true
    fi
    rm -rf "$scratch"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
php artisan octane:roadrunner --host=127.0.0.1 --port=18000 --rpc-port=16001 --rr-config=.rr.yaml --workers=1 --max-requests=10 --no-interaction >"$scratch/worker.log" 2>&1 &
pid=$!

i=0
while [ "$i" -lt 30 ]; do
    code="$(curl --noproxy '*' --max-time 2 -s -o /dev/null -w '%{http_code}' http://127.0.0.1:18000/up || true)"
    if [ "$code" = 200 ]; then
        printf 'RoadRunner responded on /up in the isolated image.\n'
        exit 0
    fi
    kill -0 "$pid" 2>/dev/null || break
    i=$((i + 1))
    sleep 1
done
tail -20 "$scratch/worker.log" >&2
exit 1

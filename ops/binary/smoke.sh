#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# Checks a built binary the way the systemd units run it (docs/binary.md):
#
#   ops/binary/smoke.sh BINARY DATABASE_URL
#
# DATABASE_URL points at an empty SQLite file or PostgreSQL database; {data} in
# it stands for the fresh data directory of the run. The check reads the PHP
# version and foresi.ini, runs app:upgrade, runs the worker (the Symfony
# Scheduler ticks inside it) until its time limit, serves the application with
# php-server and expects /health to find the database and the worker ok and the
# sign-in page to answer 200. It exits non-zero on the first failure.
set -euo pipefail

[[ $# -eq 2 ]] || { sed -n '4,13p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
binary="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
port=${PORT:-8080}

data=$(mktemp -d)
mkdir -p "$data/app" "$data/share" "$data/log"
chmod 0700 "$data/app"

# What /etc/foresi/foresi.env and the units set on a server.
export APP_ENV=prod
APP_SECRET=$(openssl rand -hex 32)
MAIL_SECRET_KEYS=$(openssl rand -base64 32)
export APP_SECRET MAIL_SECRET_KEYS
export DEFAULT_URI="http://127.0.0.1:$port"
export DATABASE_URL="${2//\{data\}/$data}"
export APP_SHARE_DIR="$data/share"
export APP_IMPORT_DIR="$data/imports"
export APP_BACKUP_DIR="$data/backups"
export APP_LOG_DIR="$data/log"
export TMPDIR="$data/app"
export XDG_DATA_HOME="$data" XDG_CONFIG_HOME="$data"
export APP_PASSWORD_BREACH_CHECK=false
# The PHP settings the units install as /etc/foresi/php.d/foresi.ini.
PHP_INI_SCAN_DIR="$(cd "$(dirname "$0")" && pwd)"
export PHP_INI_SCAN_DIR

# php-cli runs a relative script from the working directory when it is there, and from
# the embedded application only otherwise: never run it next to a bin/console.
cd "$data"

log() { printf '\n==> %s\n' "$*"; }
server=
cleanup() {
    [[ -n "$server" ]] && kill "$server" 2>/dev/null || true
    wait 2>/dev/null || true
}
trap cleanup EXIT

log "version"
"$binary" version
"$binary" build-info
cat > "$data/php.php" <<'PHP'
<?php
echo 'PHP ', PHP_VERSION, ', memory_limit ', ini_get('memory_limit'), PHP_EOL;
echo implode(',', get_loaded_extensions()), ',', implode(',', get_loaded_extensions(true)), PHP_EOL;
exit(str_starts_with(PHP_VERSION, '8.4.') && '512M' === ini_get('memory_limit') ? 0 : 1);
PHP
"$binary" php-cli "$data/php.php"

log "app:upgrade"
started=$(date +%s)
"$binary" php-cli bin/console app:upgrade --no-interaction
echo "first start (unpack, cache warmup, migrations): $(($(date +%s) - started)) s"
# Read whole before grep: grep -q stops at its match, which fails the writer under pipefail.
upgrade=$("$binary" php-cli bin/console app:upgrade --no-interaction)
grep -q 'No pending migrations' <<<"$upgrade"

log "worker"
receivers=$("$binary" php-cli bin/console app:worker:receivers)
# shellcheck disable=SC2086 # the receivers are separate arguments
"$binary" php-cli bin/console messenger:consume $receivers --time-limit=20 --no-interaction -vv

log "php-server on 127.0.0.1:$port"
"$binary" php-server --listen "127.0.0.1:$port" > "$data/server.log" 2>&1 &
server=$!
for _ in $(seq 1 60); do
    curl -sS -o /dev/null "http://127.0.0.1:$port/login" 2>/dev/null && break
    sleep 1
done
expect() {
    local status
    status=$(curl -sS -o "$data/body" -w '%{http_code}' "http://127.0.0.1:$port$1")
    if [[ "$status" != 200 ]]; then
        echo "GET $1 answered $status" >&2
        head -c 2000 "$data/body" >&2 || true
        cat "$data/server.log" >&2
        exit 1
    fi
    echo "GET $1: 200"
}
# A new installation's schedule beats every five minutes, so /health may still say
# down for it; the database and the worker that just ran must be ok.
status=$(curl -sS -o "$data/body" -w '%{http_code}' "http://127.0.0.1:$port/health")
echo "GET /health: $status"; cat "$data/body"; echo
jq -e '.checks.database.status == "ok" and .checks.worker.status == "ok"' "$data/body" > /dev/null \
    || { echo "/health: the database or the worker is not ok" >&2; cat "$data/server.log" >&2; exit 1; }
# The version build.sh named the binary after (foresi-VERSION-linux-ARCH).
version=$(basename "$binary" | sed -E 's/^foresi-(.*)-linux-[a-z0-9_]+$/\1/')
jq -e --arg version "$version" '.version == $version' "$data/body" > /dev/null \
    || { echo "/health: the version is not $version" >&2; exit 1; }
expect /login

log "the binary works with $(echo "$DATABASE_URL" | cut -d: -f1)"

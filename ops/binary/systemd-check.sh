#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# Installs a built binary with the systemd units, as docs/binary.md tells an
# operator to, on a throwaway machine (the CI runner), and checks that they work:
#
#   sudo ops/binary/systemd-check.sh BINARY
#
# SQLite, php-server on 127.0.0.1:8082. It expects /health to find the database
# and the worker ok once the web unit's app:upgrade has run, the worker to stay
# active, foresi-console to run a command as the units do, and a restart of the
# web unit to restart the worker.
set -euo pipefail

[[ $# -eq 1 && $EUID -eq 0 ]] || { sed -n '4,12p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
here="$(cd "$(dirname "$0")" && pwd)"
port=8082

log() { printf '\n==> %s\n' "$*"; }
fail() {
    echo "$*" >&2
    journalctl -u foresi-binary-web -u foresi-binary-worker --no-pager -n 200 >&2 || true
    exit 1
}

# The database and the worker ok in /health; a new installation's schedule beats only
# every five minutes, so the overall status may still be down.
healthy() {
    for _ in $(seq 1 90); do
        curl -sS "http://127.0.0.1:$port/health" 2>/dev/null \
            | jq -e '.checks.database.status == "ok" and .checks.worker.status == "ok"' > /dev/null 2>&1 && return 0
        sleep 1
    done
    return 1
}

log "installing"
id foresi > /dev/null 2>&1 || useradd --system --home-dir /var/lib/foresi --shell /usr/sbin/nologin foresi
install -m 0755 "$1" /usr/local/bin/foresi
install -m 0755 "$here/foresi-console" /usr/local/bin/foresi-console
install -d -m 0755 /etc/foresi /etc/foresi/php.d
install -m 0644 "$here/foresi.ini" /etc/foresi/php.d/foresi.ini
umask 077
cat > /etc/foresi/foresi.env <<ENV
FORESI_SERVER_ARGS=--listen 127.0.0.1:$port
DEFAULT_URI=http://127.0.0.1:$port
APP_SECRET=$(openssl rand -hex 32)
MAIL_SECRET_KEYS=$(openssl rand -base64 32)
DATABASE_URL=sqlite:////var/lib/foresi/foresi.db
APP_PASSWORD_BREACH_CHECK=false
ENV
umask 022
install -m 0644 "$here/../systemd/foresi-binary-web.service" "$here/../systemd/foresi-binary-worker.service" /etc/systemd/system/
systemctl daemon-reload

log "starting the units"
systemctl start foresi-binary-web foresi-binary-worker || fail "The units did not start."
healthy || fail "/health did not find the database and the worker ok."
curl -sS "http://127.0.0.1:$port/health"
echo

log "foresi-console"
# Read whole before grep: grep -q stops at its match, which fails the writer under pipefail.
receivers=$(foresi-console app:worker:receivers) || fail "foresi-console app:worker:receivers failed."
grep -q scheduler_foresi <<<"$receivers" || fail "foresi-console app:worker:receivers failed."
stat -c '%U %a %n' /var/lib/foresi /var/lib/foresi/app /var/lib/foresi/foresi.db
[[ "$(stat -c %U /var/lib/foresi/foresi.db)" == foresi ]] || fail "The database is not owned by foresi."

log "restarting the web unit"
before=$(systemctl show --property=MainPID --value foresi-binary-worker)
systemctl restart foresi-binary-web
healthy || fail "/health did not find the database and the worker ok after the restart."
after=$(systemctl show --property=MainPID --value foresi-binary-worker)
systemctl is-active --quiet foresi-binary-web || fail "The web unit is not active after the restart."
systemctl is-active --quiet foresi-binary-worker || fail "The worker is not active after the restart."
[[ "$before" != "$after" ]] || fail "The worker did not restart with the web unit."

log "the systemd units work"
systemctl stop foresi-binary-web foresi-binary-worker

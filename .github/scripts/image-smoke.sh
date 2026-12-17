#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# The smoke test of a published image, before the release workflow gives it its version
# tags: the checks of the job "Docker image" (image.yml), run against an image in the
# registry instead of one built in the job.
#
#   .github/scripts/image-smoke.sh IMAGE [REVISION]
#
# IMAGE is a reference the runner can pull, such as ghcr.io/foresi/foresi@sha256:…; it runs
# for the runner's own architecture. With REVISION, the image must have been built from
# that commit. It checks that the image runs as uid 33 with every PHP extension Foresi
# needs, refuses to start without APP_SECRET, and runs compose.yaml against PostgreSQL 17:
# app:upgrade migrates the empty database, the sign-in page renders, a user is created, the
# worker records a scheduler tick and /health is 200.
#
# Run it from the root of a checkout of the same commit (compose.yaml, composer.json), on a
# machine with Docker. It writes secrets/ and ci.env there. The web container publishes
# only 127.0.0.1:PORT (default 18080) instead of compose.yaml's 80 and 443, which a runner
# may already use.
set -euo pipefail

[ $# -ge 1 ] && [ $# -le 2 ] || { sed -n '4,20p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
image=$1
revision=${2:-}
cd "$(dirname "$0")/../.."

log() { printf '\n==> %s\n' "$*"; }
port=${PORT:-18080}
override=$(mktemp)
cat >"${override}" <<YAML
services:
  web:
    ports: !override
      - "127.0.0.1:${port}:80"
YAML
compose() { docker compose -f compose.yaml -f "${override}" --env-file ci.env "$@"; }

log "pulling ${image} for $(uname -m)"
docker pull "${image}"

log "the commit, the user and the PHP extensions"
if [ -n "${revision}" ]; then
	built=$(docker run --rm --entrypoint cat "${image}" /app/REVISION)
	echo "built from ${built}"
	[ "${built}" = "${revision}" ] || { echo "::error::The image was built from ${built}, not ${revision}"; exit 1; }
fi
uid=$(docker run --rm --entrypoint id "${image}" -u)
echo "uid: ${uid}"
[ "${uid}" = 33 ]
mapfile -t extensions < <(jq -r '.require | keys[] | select(startswith("ext-")) | sub("^ext-"; "")' composer.json)
extensions+=(pdo_pgsql pdo_sqlite pcntl "Zend OPcache")
docker run --rm --entrypoint php "${image}" -r '
	$missing = array_filter(array_slice($argv, 1), static fn (string $e): bool => !extension_loaded($e));
	if ($missing !== []) { fwrite(STDERR, "Missing PHP extensions: ".implode(", ", $missing)."\n"); exit(1); }
	echo "Every extension is loaded: ", implode(", ", array_slice($argv, 1)), "\n";' -- "${extensions[@]}"
docker run --rm --entrypoint frankenphp "${image}" version

log "it refuses to start without APP_SECRET"
status=0
output=$(docker run --rm \
	-e DEFAULT_URI=https://foresi.example.com \
	-e MAIL_SECRET_KEYS="k1:$(openssl rand -base64 32)" \
	-e DATABASE_URL=postgresql://foresi:foresi@127.0.0.1:5432/foresi \
	"${image}" web 2>&1) || status=$?
printf '%s\n' "${output}"
[ "${status}" -ne 0 ] || { echo "::error::The container started without APP_SECRET"; exit 1; }
grep -q 'set APP_SECRET' <<<"${output}"

log "the secrets and settings of compose.yaml"
(
	umask 022
	mkdir -p secrets
	password=$(openssl rand -hex 16)
	printf '%s' "${password}" > secrets/postgres_password
	printf 'postgresql://foresi:%s@postgres:5432/foresi?serverVersion=17&charset=utf8\n' "${password}" > secrets/database_url
	openssl rand -hex 32 > secrets/app_secret
	echo "k1:$(openssl rand -base64 32)" > secrets/mail_secret_keys
	echo "k1:$(openssl rand -base64 32)" > secrets/webhook_secret_keys
	{
		echo "FORESI_IMAGE=${image}"
		echo "FORESI_HOST=localhost"
		echo "SERVER_NAME=:80"
	} > ci.env
)

finish() {
	local status=$?
	if [ "${status}" -ne 0 ]; then
		compose ps -a || true
		compose logs --no-color || true
	fi
	compose down -v || true
	rm -f "${override}"
	exit "${status}"
}
trap finish EXIT

log "the web container upgrades the empty database and serves the sign-in page"
compose up -d web
code=000
for _ in $(seq 1 90); do
	code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${port}/login" || true)
	[ "${code}" = 200 ] && break
	sleep 2
done
echo "GET /login: ${code}"
[ "${code}" = 200 ]
# Outputs are read whole before grep: grep -q stops at its match, and a writer still
# writing then fails under pipefail (curl exits 23, others 141).
logs=$(compose logs web)
grep -q 'The database is up to date with this release' <<<"${logs}"
compose exec -T web foresi bin/console doctrine:migrations:up-to-date
[ "$(compose exec -T web id -u)" = 33 ]
page=$(curl -sf "http://127.0.0.1:${port}/login")
grep -q 'name="_password"' <<<"${page}"

log "a user is created from the console"
password="ci-$(openssl rand -hex 12)"
printf 'Owner\n%s\n%s\n' "${password}" "${password}" |
	compose run --rm -T -e APP_PASSWORD_BREACH_CHECK=false web bin/console app:user:create owner@example.com owner

log "the worker beats and the schedule ticks, and /health is 200"
compose up -d worker
# The schedule ticks every five minutes.
for _ in $(seq 1 45); do
	compose exec -T web foresi health && break
	sleep 10
done
compose exec -T web foresi health
code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${port}/health")
echo "GET /health: ${code}"
[ "${code}" = 200 ]

log "${image} passed"

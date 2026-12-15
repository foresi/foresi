#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# The upgrade and downgrade test of the official image (spec 36.15, workflow image-full.yml),
# run the way docs/docker.md tells an operator to upgrade: compose.yaml with one data volume
# and one PostgreSQL volume, and only the image changing.
#
#   .github/scripts/image-upgrade-test.sh OLD_IMAGE NEW_IMAGE OLD_SOURCE
#
# OLD_IMAGE is the image of the previous release, NEW_IMAGE the image under test, and
# OLD_SOURCE a checkout of the previous release with its development dependencies installed,
# whose performance seeder (tests/Perf/seed.php) fills the database the old image migrated.
#
#   1. The old image starts on empty volumes and migrates the database.
#   2. It is seeded: the small data set of the performance baseline, and a received document
#      uploaded through the API, whose PDF lands on the data volume.
#   3. The new image starts on the same volumes: app:upgrade must migrate (after a dump in
#      backups/ when there is anything to migrate), the seeded records and the token must read
#      the same through the API, the stored files must be unchanged, and with the worker
#      running /health must answer 200.
#   4. Downgrade: the old image on the migrated database must refuse to start and leave the
#      database as it was. When the new image brought no migration of its own, a migration
#      of a newer Foresi is recorded by hand, so that the refusal is still tested.
#
# With OLD_VERSION or NEW_VERSION set, /health of that image must report that version
# (the VERSION its build was given); without, the version it reports is only shown.
#
# Run it from the root of the repository; it writes secrets/ and ci-upgrade.env there, as
# compose.yaml reads its secrets next to itself. Docker Compose v2 is required.
set -euo pipefail

[[ $# -eq 3 ]] || { sed -n '4,28p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
old_image=$1
new_image=$2
old_source=$(cd "$3" && pwd)
[[ -f compose.yaml ]] || { echo 'Run this from the root of the repository.' >&2; exit 2; }
[[ -f "$old_source/tests/Perf/seed.php" ]] || { echo "$old_source has no tests/Perf/seed.php." >&2; exit 2; }

work=$(mktemp -d)
project=foresi-upgrade
base=http://127.0.0.1:8080

log() { printf '\n==> %s\n' "$*"; }
fail() {
	echo "::error::$*"
	exit 1
}

# The secrets of compose.yaml. The seeder writes sealed values with MAIL_SECRET_KEYS, so it
# is given the same keys as the containers.
umask 022
mkdir -p secrets
password=$(openssl rand -hex 16)
printf '%s' "$password" >secrets/postgres_password
printf 'postgresql://foresi:%s@postgres:5432/foresi?serverVersion=17&charset=utf8\n' "$password" >secrets/database_url
openssl rand -hex 32 >secrets/app_secret
echo "k1:$(openssl rand -base64 32)" >secrets/mail_secret_keys
echo "k1:$(openssl rand -base64 32)" >secrets/webhook_secret_keys
printf 'FORESI_HOST=localhost\nSERVER_NAME=:80\n' >ci-upgrade.env
# PostgreSQL on the runner's loopback, for the seeder. The web service publishes only a
# loopback port instead of 80 and 443, which a runner may already use.
cat >"$work/compose.ci.yaml" <<'YAML'
services:
  web:
    ports: !override
      - "127.0.0.1:8080:80"
  postgres:
    ports:
      - "127.0.0.1:5432:5432"
YAML

# FORESI_IMAGE comes from the environment of each call, which wins over the env file.
compose() { docker compose -p "$project" -f compose.yaml -f "$work/compose.ci.yaml" --env-file ci-upgrade.env "$@"; }
with_old() { FORESI_IMAGE=$old_image compose "$@"; }
with_new() { FORESI_IMAGE=$new_image compose "$@"; }
psql_value() { compose exec -T postgres psql -U foresi -d foresi -tAc "$1"; }
history_count() { psql_value 'SELECT count(*) FROM doctrine_migration_versions'; }
# The files of the data volume, as the new image's user reads them.
volume() { docker run --rm -v "${project}_foresi-data:/var/lib/foresi" --entrypoint bash "$new_image" -c "$1"; }

cleanup() {
	status=$?
	if [[ $status -ne 0 ]]; then
		compose ps -a || true
		compose logs --no-color --tail=300 || true
	fi
	compose down -v --remove-orphans >/dev/null 2>&1 || true
	rm -rf "$work"
	exit "$status"
}
trap cleanup EXIT

wait_for_login() {
	local code=000
	for _ in $(seq 1 120); do
		code=$(curl -s -o /dev/null -w '%{http_code}' "$base/login" || true)
		[[ "$code" == 200 ]] && return 0
		sleep 2
	done
	fail "GET /login answered $code, not 200"
}

# /health answers its JSON with 503 too, as long as the worker has not beaten yet.
check_version() {
	local which=$1 want=$2 have
	have=$(curl -s "$base/health" | jq -r '.version // empty')
	echo "The $which image reports version ${have:-(none)}."
	[[ -z "$want" || "$have" == "$want" ]] || fail "The $which image reports version '$have', not '$want'."
}

api() { curl -fsS -H "Authorization: Bearer $token" -H 'Accept: application/json' "$@"; }

# What must read the same before and after the upgrade: the first hundred invoices and
# contacts by id, the uploaded document, and the checksums of the stored files.
snapshot() {
	local out=$1
	{
		echo '# invoices'
		api "$base/api/v1/invoices?limit=100" | jq -c '[.data[].id]'
		echo '# contacts'
		api "$base/api/v1/contacts?limit=100" | jq -c '[.data[].id]'
		echo '# received document'
		api "$base/api/v1/received-documents/$document" | jq -c '.data | {id, source}'
		echo '# stored files'
		# The stored documents (share/<env>/attachments); the locks and cache pools beside them
		# change on their own.
		volume "cd /var/lib/foresi/share && find . -type f -path '*/attachments/*' -print0 | sort -z | xargs -0 -r sha256sum"
	} >"$out"
}

log "Old image $old_image: start on empty volumes"
with_old up -d postgres web
wait_for_login
# Into a file first: grep -q would close the pipe early, and pipefail would fail the logs.
with_old logs web >"$work/old-web.log"
grep -q 'The database is up to date with this release' "$work/old-web.log" || fail 'The old image did not report an up-to-date database.'
check_version old "${OLD_VERSION:-}"

log 'Seed the small data set of the performance baseline (from the old release)'
(
	DATABASE_URL="postgresql://foresi:${password}@127.0.0.1:5432/foresi?serverVersion=17&charset=utf8" \
		APP_SECRET="$(<secrets/app_secret)" \
		MAIL_SECRET_KEYS="$(<secrets/mail_secret_keys)" \
		WEBHOOK_SECRET_KEYS="$(<secrets/webhook_secret_keys)"
	export DATABASE_URL APP_SECRET MAIL_SECRET_KEYS WEBHOOK_SECRET_KEYS
	cd "$old_source"
	php -d memory_limit=-1 tests/Perf/seed.php --size=small >/dev/null
)
owner=$(jq -r '.owner.email' "$old_source/var/perf/seed.json")
echo "Seeded; the owner is $owner."

log 'Issue an API token and upload a received document with a PDF'
token=$(with_old exec -T web foresi bin/console app:api-token:issue "$owner" --name=Upgrade --scope=write --days=30 --no-ansi |
	grep -o 'foresi_pat_[A-Za-z0-9_-]*' | head -1)
[[ -n "$token" ]] || fail "No API token for $owner."
# A one-page PDF, made here so that the test needs no file of its own.
pdf=$(
	cat <<'PDF'
%PDF-1.4
1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj
2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj
3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >> endobj
trailer << /Root 1 0 R >>
%%EOF
PDF
)
jq -n --arg content "$(printf '%s\n' "$pdf" | base64 -w0)" '{file_name: "upgrade-test.pdf", content_base64: $content}' >"$work/upload.json"
document=$(api -X POST -H 'Content-Type: application/json' -H "Idempotency-Key: upgrade-$(openssl rand -hex 8)" \
	--data @"$work/upload.json" "$base/api/v1/received-documents/upload" | jq -r '.data.id')
[[ -n "$document" && "$document" != null ]] || fail 'The upload answered no document.'
echo "Uploaded received document $document."

snapshot "$work/before.txt"
cat "$work/before.txt"
grep -q '^[0-9a-f]\{64\}  \./.*/attachments/' "$work/before.txt" || fail 'The upload stored no file on the data volume.'
history_before=$(history_count)
echo "Executed migrations: $history_before"

log "New image $new_image: the same volumes"
with_old stop web
with_new up -d web
wait_for_login
with_new logs web >"$work/web.log"
grep -q 'The database is up to date with this release' "$work/web.log" || fail 'app:upgrade did not finish in the new image.'
with_new exec -T web foresi bin/console doctrine:migrations:up-to-date
check_version new "${NEW_VERSION:-}"
history_after=$(history_count)
history_upgraded=$history_after
echo "Executed migrations: $history_before before, $history_after after."
if ((history_after > history_before)); then
	dump=$(sed -n 's/.*Dumped the database to \(\S*\).*/\1/p' "$work/web.log" | tail -1)
	[[ -n "$dump" ]] || fail 'The new image migrated without a dump first.'
	volume "test -s '$dump'" || fail "The dump $dump is missing or empty."
	echo "Dumped before migrating: $dump"
else
	echo 'The new image brings no migration of its own: nothing to dump.'
fi

log 'The seeded records, the token and the stored files read the same'
snapshot "$work/after.txt"
diff -u "$work/before.txt" "$work/after.txt" || fail 'The data read differently after the upgrade.'

log 'The worker of the new image runs, and /health is 200'
with_new up -d worker
# The schedule ticks every five minutes.
for _ in $(seq 1 45); do
	with_new exec -T web foresi health >/dev/null 2>&1 && break
	sleep 10
done
with_new exec -T web foresi health
code=$(curl -s -o /dev/null -w '%{http_code}' "$base/health")
[[ "$code" == 200 ]] || fail "GET /health answered $code."

log 'Downgrade: the old image refuses the migrated database'
with_new stop web worker
synthetic=''
if ((history_after == history_before)); then
	# A migration in the namespace of an installed module that the old release does not have,
	# as a newer Foresi would leave it.
	synthetic='Foresi\Instance\Migrations\Version29991231235959'
	psql_value "INSERT INTO doctrine_migration_versions (version, executed_at, execution_time) VALUES ('${synthetic}', now(), 0)" >/dev/null
	echo "No new migrations since the old release: recorded $synthetic as a newer Foresi would."
	history_after=$(history_count)
fi
backups_before=$(volume 'ls -1 /var/lib/foresi/backups | wc -l')
status=0
# The web role exits when app:upgrade refuses; if it served instead, the timeout ends it.
timeout 300 env FORESI_IMAGE="$old_image" docker compose -p "$project" -f compose.yaml -f "$work/compose.ci.yaml" \
	--env-file ci-upgrade.env run --rm -T --no-deps web >"$work/downgrade.log" 2>&1 || status=$?
cat "$work/downgrade.log"
((status != 0)) || fail 'The old image started on a database a newer Foresi migrated.'
((status != 124)) || fail 'The old image did not refuse the database within 5 minutes.'
grep -q 'a newer Foresi migrated this database' "$work/downgrade.log" || fail 'The old image failed, but not with the downgrade refusal.'
[[ "$(history_count)" == "$history_after" ]] || fail 'The refused downgrade changed the migration history.'
[[ "$(volume 'ls -1 /var/lib/foresi/backups | wc -l')" == "$backups_before" ]] || fail 'The refused downgrade wrote a dump.'

log 'Passed'
{
	echo "### Upgrade test ($(uname -m))"
	echo
	echo "- From \`$old_image\` to \`$new_image\` on the same data volume and PostgreSQL database."
	echo "- Migrations: $history_before executed before the upgrade, $history_upgraded after it."
	if [[ -n "$synthetic" ]]; then
		echo "- Downgrade refused. No new migration since the old release, so a newer one was recorded by hand."
	else
		echo "- Downgrade refused on the migrations of the new image."
	fi
} >>"${GITHUB_STEP_SUMMARY:-/dev/null}"

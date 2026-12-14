#!/bin/bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# The entrypoint of the Foresi image, installed as /usr/local/bin/foresi. The first
# argument is the role of the container:
#
#   web         brings the database to this release (app:upgrade), then serves HTTP (default)
#   worker      waits until the database is up to date, then consumes the queues and runs
#               the schedule
#   upgrade     runs app:upgrade and exits, for FORESI_MIGRATE=off
#   health      the checks of /health (app:health), for the HEALTHCHECK of the image
#   anything else, such as `bin/console app:user:create …`, runs as it is
#
# Before the role starts, every secret that has a *_FILE form is read from its file, the
# required settings are checked and the default language is applied. See docs/docker.md.
set -euo pipefail

cd /app

log() { printf '[foresi] %s\n' "$*" >&2; }
fail() {
	log "ERROR: $*"
	exit 1
}
console() { php bin/console --no-interaction "$@"; }

# NAME_FILE names a file that holds NAME, as Docker and compose secrets give them.
read_secret_files() {
	local name file
	for name in APP_SECRET DATABASE_URL MAIL_SECRET_KEYS WEBHOOK_SECRET_KEYS AI_READER_API_KEY \
		SYSTEM_MAILER_DSN OPERATOR_MAILER_DSN MAIL_INBOUND_PASSWORD; do
		file="${name}_FILE"
		[ -n "${!file:-}" ] || continue
		[ -z "${!name:-}" ] || fail "both $name and $file are set; set one of them"
		[ -r "${!file}" ] || fail "$file names ${!file}, which cannot be read"
		# A trailing newline, as an editor or `echo` leaves it, is not part of the value.
		export "$name=$(<"${!file}")"
		unset "$file"
	done
}

# The settings no default can replace. The image never generates them: a lost APP_SECRET
# voids every link already e-mailed, and lost MAIL_SECRET_KEYS leave the sealed secrets
# unreadable, so the operator keeps them.
check_required() {
	local missing=() name
	for name in APP_SECRET MAIL_SECRET_KEYS DEFAULT_URI DATABASE_URL; do
		[ -n "${!name:-}" ] || missing+=("$name")
	done
	[ ${#missing[@]} -eq 0 ] && return
	log "ERROR: set ${missing[*]} (or ${missing[*]/%/_FILE}); the container does not start without them."
	log "  APP_SECRET:       openssl rand -hex 32"
	log "  MAIL_SECRET_KEYS: echo \"k1:\$(openssl rand -base64 32)\""
	log "  DEFAULT_URI:      the public address, such as https://foresi.example.com"
	log "  DATABASE_URL:     such as postgresql://foresi:…@postgres:5432/foresi?serverVersion=17&charset=utf8"
	log "See docs/docker.md and docs/reference/environment.md."
	exit 1
}

# The MCP server answers only for the hosts it is told; by default the host of DEFAULT_URI.
default_mcp_hosts() {
	[ -z "${MCP_ALLOWED_HOSTS:-}" ] || return 0
	local host=${DEFAULT_URI#*://}
	host=${host%%/*}
	host=${host##*@}
	host=${host%:*}
	export MCP_ALLOWED_HOSTS="$host"
}

# The default language is read when the container of the application is built, so a
# language other than the image's rebuilds the cache once, in this container.
apply_language() {
	local want=${FORESI_DEFAULT_LANGUAGE:-} have=en file=config/packages/foresi.yaml
	[ -n "$want" ] || return 0
	[[ "$want" =~ ^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$ ]] || fail "FORESI_DEFAULT_LANGUAGE=$want is not a language code, such as cs"
	if [ -f "$file" ]; then
		have=$(sed -n 's/^[[:space:]]*foresi\.default_language:[[:space:]]*//p' "$file")
	fi
	[ "$want" != "$have" ] || return 0
	log "default language $want: rebuilding the cache"
	printf 'parameters:\n    foresi.default_language: %s\n' "$want" >"$file"
	if ! console cache:clear >/dev/null; then
		rm -f "$file"
		fail "the cache could not be built with FORESI_DEFAULT_LANGUAGE=$want (is it a language an installed module offers?)"
	fi
}

prepare_data_dir() {
	local dir
	for dir in "$APP_SHARE_DIR" "$APP_IMPORT_DIR" "$APP_BACKUP_DIR" "$APP_LOG_DIR" \
		/var/lib/foresi/sessions "$XDG_DATA_HOME" "$XDG_CONFIG_HOME"; do
		mkdir -p "$dir" 2>/dev/null || true
		[ -w "$dir" ] || fail "$dir is not writable by uid $(id -u); give the data volume to uid 33 (chown -R 33:33)"
	done
}

wait_for_database() {
	local attempt error
	for attempt in $(seq 1 60); do
		if error=$(console dbal:run-sql --quiet 'SELECT 1' 2>&1); then
			return 0
		fi
		[ $((attempt % 10)) -ne 1 ] || log "waiting for the database ($attempt/60)"
		sleep 2
	done
	log "the database cannot be reached:"
	printf '%s\n' "$error" >&2
	exit 1
}

upgrade() {
	local options=() status=0
	[ "${FORESI_BACKUP_BEFORE_MIGRATE:-1}" != 0 ] || options+=(--no-backup)
	console app:upgrade "${options[@]}" || status=$?
	case "$status" in
	0) ;;
	2) fail "the database is still on the migration history of Foresi before 0.9.0: upgrade it to 0.9 first (docs/upgrading.md)" ;;
	*) fail "app:upgrade failed; the database was not changed by this image (see above)" ;;
	esac
}

role=${1:-web}

# The health check reads only the settings, so it does not wait or rebuild anything.
if [ "$role" = health ]; then
	read_secret_files
	exec php bin/console --no-interaction app:health
fi

read_secret_files
check_required
default_mcp_hosts
prepare_data_dir
apply_language

case "$role" in
web)
	case "${FORESI_MIGRATE:-auto}" in
	auto)
		wait_for_database
		upgrade
		;;
	off) log "FORESI_MIGRATE=off: the database is not upgraded; run the role upgrade first" ;;
	*) fail "FORESI_MIGRATE is auto or off, not ${FORESI_MIGRATE}" ;;
	esac
	log "serving $SERVER_NAME"
	exec frankenphp run --config /etc/frankenphp/Caddyfile
	;;
worker)
	wait_for_database
	waited=0
	until console doctrine:migrations:up-to-date >/dev/null 2>&1; do
		[ $((waited % 60)) -ne 0 ] || log "waiting for the web container to upgrade the database"
		sleep 5
		waited=$((waited + 5))
	done
	# The receivers of the installed modules, in the order the worker takes them.
	read -r -a receivers <<<"$(console app:worker:receivers)"
	log "consuming ${receivers[*]}"
	exec php bin/console --no-interaction messenger:consume "${receivers[@]}" \
		--memory-limit=256M --time-limit=3600
	;;
upgrade)
	wait_for_database
	upgrade
	;;
*)
	exec "$@"
	;;
esac

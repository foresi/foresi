#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# Zero-downtime deploy of Foresi: builds a git ref into releases/<timestamp>,
# links the shared files, migrates the database and switches the `current`
# symlink atomically. See docs/operations.md.
#
#   ops/deploy.sh [git-ref]          # default: $DEPLOY_REF or main
#
# Everything below can be set in the environment (or in $DEPLOY_ROOT/deploy.env,
# which is read first). No secret belongs here: the application reads its
# secrets from shared/.env.local and the backup reads its own from files.
set -euo pipefail

DEPLOY_ROOT=${DEPLOY_ROOT:-/srv/foresi}
if [[ -f "$DEPLOY_ROOT/deploy.env" ]]; then
    # shellcheck source=/dev/null
    source "$DEPLOY_ROOT/deploy.env"
fi

REPO_URL=${REPO_URL:-https://github.com/foresi/foresi.git}
DEPLOY_REF=${1:-${DEPLOY_REF:-main}}
PHP=${PHP:-php}
COMPOSER=${COMPOSER:-composer}
KEEP_RELEASES=${KEEP_RELEASES:-5}
# Files and directories that live in shared/ and are symlinked into each release.
SHARED_FILES=${SHARED_FILES:-.env.local}
SHARED_DIRS=${SHARED_DIRS:-var/share var/imports var/backups}
# Run after the switch so the PHP-FPM workers drop their opcache and realpath cache.
RELOAD_FPM_COMMAND=${RELOAD_FPM_COMMAND:-sudo systemctl reload php8.4-fpm}
# 1: app:upgrade dumps the database into var/backups before pending migrations run;
# 0 leaves it out (--no-backup), such as where the disk is snapshotted.
PRE_MIGRATE_BACKUP=${PRE_MIGRATE_BACKUP:-1}
# A command run before pending migrations as well, such as "ops/backup.sh --tag pre-migrate"
# for a restic snapshot off the server; none by default.
BACKUP_COMMAND=${BACKUP_COMMAND:-}
# 1: ask the workers to exit after their current message, so the supervisor
# starts them again on the new release.
STOP_WORKERS=${STOP_WORKERS:-1}
# 1: deploy even when the ref is the commit that `current` already runs.
FORCE=${FORCE:-0}

RELEASES="$DEPLOY_ROOT/releases"
SHARED="$DEPLOY_ROOT/shared"
CURRENT="$DEPLOY_ROOT/current"
MIRROR="$DEPLOY_ROOT/repo.git"
LOCK="$DEPLOY_ROOT/.deploy.lock"

export APP_ENV=prod APP_DEBUG=0 COMPOSER_NO_INTERACTION=1

log() { printf '[deploy %s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
fail() { log "ERROR: $*" >&2; exit 1; }

mkdir -p "$RELEASES" "$SHARED"
mkdir "$LOCK" 2>/dev/null || fail "another deploy is running (remove $LOCK if it is stale)"

RELEASE=""
SWITCHED=0
cleanup() {
    local status=$?
    if [[ $status -ne 0 && $SWITCHED -eq 0 && -n "$RELEASE" && -d "$RELEASE" ]]; then
        log "removing the unfinished release $RELEASE"
        rm -rf "$RELEASE"
    fi
    rmdir "$LOCK" 2>/dev/null || true
    exit "$status"
}
trap cleanup EXIT

for file in $SHARED_FILES; do
    [[ -e "$SHARED/$file" ]] || fail "missing shared file $SHARED/$file (see docs/operations.md)"
done

log "fetching $REPO_URL"
if [[ -d "$MIRROR" ]]; then
    git --git-dir="$MIRROR" remote set-url origin "$REPO_URL"
    git --git-dir="$MIRROR" fetch --prune --tags origin '+refs/heads/*:refs/heads/*'
else
    git clone --mirror "$REPO_URL" "$MIRROR"
fi
REVISION=$(git --git-dir="$MIRROR" rev-parse --verify "$DEPLOY_REF^{commit}") || fail "unknown ref $DEPLOY_REF"

PREVIOUS=""
if [[ -L "$CURRENT" ]]; then
    PREVIOUS=$(cd -P "$CURRENT" && pwd)
    if [[ "$FORCE" != 1 && -f "$PREVIOUS/REVISION" && "$(cat "$PREVIOUS/REVISION")" == "$REVISION" ]]; then
        log "$DEPLOY_REF ($REVISION) is already live in $PREVIOUS; nothing to do (FORCE=1 deploys again)"
        exit 0
    fi
fi

RELEASE="$RELEASES/$(date -u '+%Y%m%d%H%M%S')"
[[ -e "$RELEASE" ]] && fail "$RELEASE exists already"
log "building $DEPLOY_REF ($REVISION) in $RELEASE"
mkdir -p "$RELEASE"
git --git-dir="$MIRROR" archive --format=tar "$REVISION" | tar -x -C "$RELEASE"
printf '%s\n' "$REVISION" > "$RELEASE/REVISION"
# The version /health reports: the release's own tag, or the newest one with the commits since.
git --git-dir="$MIRROR" describe --tags --always "$REVISION" | sed 's/^v//' > "$RELEASE/VERSION"

log "linking shared files"
for file in $SHARED_FILES; do
    mkdir -p "$(dirname "$RELEASE/$file")"
    rm -f "$RELEASE/$file"
    ln -s "$SHARED/$file" "$RELEASE/$file"
done
for dir in $SHARED_DIRS; do
    mkdir -p "$SHARED/$dir" "$(dirname "$RELEASE/$dir")"
    rm -rf "${RELEASE:?}/$dir"
    ln -s "$SHARED/$dir" "$RELEASE/$dir"
done
# The Tailwind binary is a download, not data: take the previous release's copy.
if [[ -n "$PREVIOUS" && -d "$PREVIOUS/var/tailwind" ]]; then
    cp -R "$PREVIOUS/var/tailwind" "$RELEASE/var/tailwind"
fi

cd "$RELEASE"
console() { "$PHP" bin/console --env=prod --no-interaction "$@"; }

log "installing dependencies"
"$COMPOSER" install --no-dev --optimize-autoloader --classmap-authoritative --no-progress

# Every installed module must be written for this release's module API (ADR 0044), before
# anything builds on it or touches the database; the command names each one that is not.
log "checking the modules against the module API"
console app:modules:check

log "building assets"
console importmap:install
console tailwind:build --minify
console asset-map:compile

log "warming the cache"
console cache:clear
console cache:warmup

# Every step that brings the database to this release, in one command (ADR 0056): the
# upgrade lock, the rename of the migrations of modules that changed their name, the
# check of the migration history, the refusal of a database a newer Foresi migrated, a
# dump into var/backups when migrations are pending, the migrations in one transaction
# and the default views. A database still on the global migration history, before the
# module baselines (ADR 0034), is left alone (exit 2): the operator backs it up and runs
# app:migrations:rebase, then app:upgrade, from current (see docs/upgrading.md).
if [[ -n "$BACKUP_COMMAND" ]] && ! console doctrine:migrations:up-to-date >/dev/null 2>&1; then
    log "pending migrations: running the backup command first"
    bash -c "$BACKUP_COMMAND"
fi
no_backup=""
if [[ "$PRE_MIGRATE_BACKUP" != 1 ]]; then
    no_backup="--no-backup"
fi
log "upgrading the database"
upgrade=0
console app:upgrade $no_backup || upgrade=$?
if [[ "$upgrade" == 2 ]]; then
    log "the database is on the global migration history: no migrations ran."
    log "back it up (ops/backup.sh --tag pre-rebase), then run app:migrations:rebase and app:upgrade from current"
elif [[ "$upgrade" != 0 ]]; then
    fail "the upgrade of the database failed (app:upgrade); the live release is unchanged"
fi

log "switching current to $RELEASE"
ln -sfn "$RELEASE" "$DEPLOY_ROOT/.current.tmp"
mv -fT "$DEPLOY_ROOT/.current.tmp" "$CURRENT" 2>/dev/null \
    || mv -fh "$DEPLOY_ROOT/.current.tmp" "$CURRENT"
SWITCHED=1

if [[ -n "$RELOAD_FPM_COMMAND" ]]; then
    log "reloading PHP-FPM: $RELOAD_FPM_COMMAND"
    bash -c "$RELOAD_FPM_COMMAND"
fi

if [[ "$STOP_WORKERS" == 1 ]]; then
    # The stop signal is kept in the cache of the release the workers run from,
    # so it is sent from the previous release; they restart on the new one.
    log "asking the workers to restart"
    if [[ -n "$PREVIOUS" && -d "$PREVIOUS" ]]; then
        (cd "$PREVIOUS" && "$PHP" bin/console --env=prod --no-interaction messenger:stop-workers) \
            || log "warning: the previous release could not signal its workers"
    fi
    console messenger:stop-workers
fi

log "keeping the last $KEEP_RELEASES releases"
LIVE=$(cd -P "$CURRENT" && pwd)
count=0
while IFS= read -r old; do
    count=$((count + 1))
    if [[ $count -gt $KEEP_RELEASES && "$RELEASES/$old" != "$LIVE" ]]; then
        log "removing $old"
        rm -rf "${RELEASES:?}/$old"
    fi
done < <(find "$RELEASES" -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | sort -r)

log "done: $DEPLOY_REF ($REVISION) is live"

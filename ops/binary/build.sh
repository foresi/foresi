#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# Builds the standalone Foresi binary (a preview, docs/binary.md): FrankenPHP and
# PHP 8.4 with the application of this checkout embedded, for the machine's own
# architecture (linux x86_64 or aarch64, glibc 2.28 or newer).
#
#   ops/binary/build.sh OUTPUT_DIR
#
# 1. Prepares the application as ops/deploy.sh does: git archive of HEAD,
#    # The modules are path repositories, which Composer links into vendor/; the binary
    # unpacks no symlinks, so they are copied.
    COMPOSER_MIRROR_PATH_REPOS=1 composer install --no-dev, the assets compiled. No cache is warmed: the
#    compiled container holds absolute paths, so the binary warms its cache where
#    it unpacks the application, on its first start.
# 2. Runs FrankenPHP's static-builder-gnu image (pinned by digest below), which
#    compiles PHP, its libraries and FrankenPHP from source and embeds the
#    application.
# 3. Writes OUTPUT_DIR/foresi-VERSION-linux-ARCH, its .sha256, and
#    OUTPUT_DIR/build-time-ARCH.json with the seconds of each step.
#
# Runs on Linux and needs git, PHP 8.4 with Composer, and Docker. The environment can set
# WORK_DIR, a directory kept between builds (the builder's downloads and
# compiled libraries in WORK_DIR/dist make a second build faster), and
# GITHUB_TOKEN, which the builder uses for its downloads from GitHub.
set -euo pipefail

# FrankenPHP 1.14.1, the builder of glibc binaries (amd64 and arm64).
BUILDER=${BUILDER:-dunglas/frankenphp:static-builder-gnu-1.14.1@sha256:957813a3511cd5277a42e2227d0c5f7398ca7b6b813c3e40bbd31fc90c7cb22d}
PHP_VERSION=8.4
# Every ext-* of the composer.json files and of composer.lock that production
# loads, the database drivers, opcache, and pcntl and posix for the worker.
PHP_EXTENSIONS=bcmath,ctype,curl,dom,fileinfo,filter,gd,iconv,intl,mbstring,opcache,openssl,pcntl,pdo,pdo_pgsql,pdo_sqlite,phar,posix,session,simplexml,sodium,tokenizer,xml,xmlreader,xmlwriter,zip,zlib

[[ $# -eq 1 ]] || { sed -n '4,23p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
root="$(cd "$(dirname "$0")/../.." && pwd)"
mkdir -p "$1"
out="$(cd "$1" && pwd)"
work=${WORK_DIR:-$(mktemp -d)}
mkdir -p "$work"
work="$(cd "$work" && pwd)"

case "$(uname -m)" in
    x86_64 | aarch64) arch=$(uname -m) ;;
    *) echo "Unsupported architecture: $(uname -m)" >&2; exit 1 ;;
esac
version=$(git -C "$root" describe --tags --always | sed 's/^v//')
log() { printf '\n==> %s\n' "$*"; }

started=$(date +%s)

log "preparing the application ($version)"
app="$work/app"
rm -rf "$app"
mkdir -p "$app"
git -C "$root" archive --format=tar HEAD | tar -x -C "$app"
git -C "$root" rev-parse HEAD > "$app/REVISION"
# The binary is a production build; real environment variables still win.
printf 'APP_ENV=prod\nAPP_DEBUG=0\n' > "$app/.env.local"
(
    cd "$app"
    # The modules are path repositories, which Composer links into vendor/; the binary
    # unpacks no symlinks, so they are copied.
    COMPOSER_MIRROR_PATH_REPOS=1 composer install --no-dev --optimize-autoloader --classmap-authoritative --no-progress --no-interaction
    console() { php bin/console --env=prod --no-interaction "$@"; }
    console app:modules:check
    console importmap:install
    console tailwind:build --minify
    console asset-map:compile
)
# Nothing built for this machine goes in: the cache holds this directory's paths,
# and the Tailwind binary is only needed to build.
rm -rf "${app:?}/var"
prepared=$(date +%s)

log "building the binary with $BUILDER"
mkdir -p "$work/dist"
docker run --rm \
    -v "$app:/app:ro" \
    -v "$work/dist:/go/src/app/dist" \
    -e EMBED=/app \
    -e PHP_VERSION="$PHP_VERSION" \
    -e PHP_EXTENSIONS="$PHP_EXTENSIONS" \
    -e GITHUB_TOKEN \
    "$BUILDER"
built=$(date +%s)

binary="$out/foresi-$version-linux-$arch"
cp "$work/dist/frankenphp-linux-$arch" "$binary"
chmod 0755 "$binary"
(cd "$out" && sha256sum "$(basename "$binary")" > "$(basename "$binary").sha256")

cat > "$out/build-time-$arch.json" <<JSON
{"version": "$version", "arch": "$arch", "prepare_seconds": $((prepared - started)), "build_seconds": $((built - prepared)), "total_seconds": $((built - started)), "bytes": $(wc -c < "$binary")}
JSON
log "built $binary in $((built - started)) s (application $((prepared - started)) s, binary $((built - prepared)) s)"

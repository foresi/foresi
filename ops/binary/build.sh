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
#    composer install --no-dev, the assets compiled. No cache is warmed: the
#    compiled container holds absolute paths, so the binary warms its cache where
#    it unpacks the application, on its first start.
# 2. Runs FrankenPHP's static-builder-gnu image (pinned by digest in builder.env), which
#    compiles PHP, its libraries and FrankenPHP from source and embeds the
#    application.
# 3. Writes OUTPUT_DIR/foresi-VERSION-linux-ARCH, its .sha256, and
#    OUTPUT_DIR/build-time-ARCH.json with the seconds of each step.
#
# Runs on Linux and needs git, PHP 8.4 with Composer, and Docker. The environment can set
# WORK_DIR, a directory kept between builds (the builder's downloads and
# compiled libraries in WORK_DIR/dist make a second build faster),
# GITHUB_TOKEN, which the builder uses for its downloads from GitHub, and
# FORESI_VERSION, the version of a release cut after its commit (by default
# git describe).
set -euo pipefail

# The builder, the PHP version and the extensions; CI keys the builder's cache on them.
# shellcheck source=SCRIPTDIR/builder.env
source "$(dirname "$0")/builder.env"

[[ $# -eq 1 ]] || { sed -n '4,25p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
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
version=${FORESI_VERSION:-$(git -C "$root" describe --tags --always)}
version=${version#v}
log() { printf '\n==> %s\n' "$*"; }

started=$(date +%s)

log "preparing the application ($version)"
app="$work/app"
rm -rf "$app"
mkdir -p "$app"
git -C "$root" archive --format=tar HEAD | tar -x -C "$app"
git -C "$root" rev-parse HEAD > "$app/REVISION"
printf '%s\n' "$version" > "$app/VERSION"
# The binary is a production build; real environment variables still win.
printf 'APP_ENV=prod\nAPP_DEBUG=0\n' > "$app/.env.local"
(
    cd "$app"
    composer install --no-dev --optimize-autoloader --classmap-authoritative --no-progress --no-interaction
    # The modules are path repositories that composer.json links into vendor/, and the
    # binary unpacks no symlinks: put a copy in the place of each link.
    find vendor -type l | while read -r link; do
        target=$(readlink -f "$link")
        rm "$link"
        cp -R "$target" "$link"
    done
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
# The builder skips linking FrankenPHP when the binary of a previous build is in its
# cache, and that binary holds the previous build's application: remove it.
rm -f "$work/dist/buildroot/bin/frankenphp"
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

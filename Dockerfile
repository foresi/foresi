# syntax=docker/dockerfile:1
# SPDX-License-Identifier: AGPL-3.0-only
#
# The image of a Foresi application, served by FrankenPHP (Caddy with PHP built in) in
# classic mode, as uid 33. One image, a role per container: `web` (the default) and
# `worker`; see docker/entrypoint.sh and docs/docker.md.
#
#   docker build -t foresi .
#
# In this repository it builds the official image: the whole application, every module.
# The same file, with docker/ and .dockerignore, is part of the skeleton (bin/skeleton), so
# an application that installs other modules builds its own image from its composer.json
# and composer.lock the same way ("Build an application's image" in docs/docker.md).
#
# Stages: `php` is FrankenPHP with the PHP extensions Foresi needs, `builder` installs and
# builds the application on it, and `prod` copies the server, PHP, the extensions and the
# libraries they load onto a slim Debian, as dunglas/symfony-docker does. The base images
# are pinned by digest: the FrankenPHP tags are rebuilt whenever the PHP images change.
# They are written in the FROM lines, not in build arguments, so that Dependabot (docker)
# proposes the new digests.

FROM dunglas/frankenphp:1.14.1-php8.4-trixie@sha256:055ee96d7d3dc72e7017bdb0e538bb8f979420e166343528b11af6c53183dd2f AS php

SHELL ["/bin/bash", "-euo", "pipefail", "-c"]

# The base has ctype, curl, dom, fileinfo, iconv, mbstring, openssl, pdo_sqlite, sodium, xml
# and zlib built in. pcntl lets the worker finish its message on a stop signal.
RUN install-php-extensions gd intl opcache pcntl pdo_pgsql zip @composer

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-foresi.ini


FROM php AS builder

SHELL ["/bin/bash", "-euo", "pipefail", "-c"]

# The commit the image is built from, written to REVISION as ops/deploy.sh does, and the
# release, written to VERSION for /health; a build without it reports dev and the commit.
ARG FORESI_REVISION=""
ARG FORESI_VERSION=""

WORKDIR /app

# The data directories are compiled into the cache as absolute paths, so they are set here,
# the same as in the prod stage, and cannot be changed when the container runs.
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=/var/lib/foresi/share \
    APP_IMPORT_DIR=/var/lib/foresi/imports \
    APP_BACKUP_DIR=/var/lib/foresi/backups \
    APP_LOG_DIR=/var/lib/foresi/log \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    COMPOSER_CACHE_DIR=/tmp/composer-cache \
    COMPOSER_MEMORY_LIMIT=-1

# The application, with composer.lock. Composer needs the sources of path repositories too:
# the modules under src/ and packages/ here, an application's own modules under modules/.
COPY . .

# The steps of ops/deploy.sh that build a release, without the database. APP_SECRET only
# lets the console boot here; the container is given the real one when it runs.
RUN --mount=type=cache,target=/tmp/composer-cache <<-'EOF'
	# An application may have no configuration of its own; the prod stage copies the
	# directory, and the entrypoint writes the default language there.
	mkdir -p config/packages
	mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
	composer check-platform-reqs --no-dev
	composer install --no-dev --prefer-dist --no-progress --no-scripts --optimize-autoloader --classmap-authoritative
	# Before the cache is warmed: it holds the version.
	[ -z "$FORESI_REVISION" ] || printf '%s\n' "$FORESI_REVISION" > REVISION
	[ -z "$FORESI_VERSION" ] || printf '%s\n' "${FORESI_VERSION#v}" > VERSION
	export APP_SECRET=image-build-only
	console() { php bin/console --no-interaction "$@"; }
	console app:modules:check
	console assets:install public
	console importmap:install
	console tailwind:build --minify
	console asset-map:compile
	console cache:clear
	console cache:warmup
	# The Tailwind binary is a download for the build; the built CSS stays.
	rm -rf var/tailwind/v* var/log var/share var/imports var/backups var/data.db
EOF

# The libraries FrankenPHP, PHP, pg_dump and the extensions load, for the slim stage.
# hadolint ignore=DL3008
RUN <<-'EOF'
	apt-get update
	apt-get install -y --no-install-recommends libtree
	rm -rf /var/lib/apt/lists/*
	mkdir -p /tmp/libs
	for target in /usr/local/bin/frankenphp /usr/local/bin/php \
		$(find "$(php -r 'echo ini_get("extension_dir");')" -maxdepth 2 -name '*.so'); do
		libtree -pv "$target" 2>/dev/null | grep -oP '(?:── )\K/\S+(?= \[)' | while IFS= read -r lib; do
			[ -f "$lib" ] && cp -n "$lib" /tmp/libs/
		done
	done
EOF


FROM debian:13-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0 AS prod

SHELL ["/bin/bash", "-euo", "pipefail", "-c"]

LABEL org.opencontainers.image.title="Foresi" \
      org.opencontainers.image.description="Foresi, an open source business system for small firms" \
      org.opencontainers.image.source="https://github.com/foresi/foresi" \
      org.opencontainers.image.licenses="AGPL-3.0-only" \
      org.opencontainers.image.vendor="Foresi"

# pg_dump of the database's major version, for the dump app:upgrade takes before it
# migrates; ca-certificates for every outgoing call; tzdata for APP_TIMEZONE; libcap2-bin
# only to let FrankenPHP bind ports 80 and 443 as www-data, then removed.
# hadolint ignore=DL3008
RUN <<-'EOF'
	apt-get update
	apt-get install -y --no-install-recommends ca-certificates postgresql-client-17 tzdata libcap2-bin
	rm -rf /var/lib/apt/lists/*
EOF

ENV PHP_INI_DIR=/usr/local/etc/php

COPY --from=builder /tmp/libs/ /usr/lib/foresi/
COPY --from=builder /usr/local/bin/frankenphp /usr/local/bin/php /usr/local/bin/
COPY --from=builder /usr/local/lib/php /usr/local/lib/php
COPY --from=builder /usr/local/etc/php /usr/local/etc/php
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/foresi

# The data volume: share/ (uploads and documents, APP_SHARE_DIR), imports/, backups/ (the
# dumps of app:upgrade), log/, sessions/ and caddy/ (certificates and Caddy's state). The
# paths are those of the builder stage, which compiled them into the cache.
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=/var/lib/foresi/share \
    APP_IMPORT_DIR=/var/lib/foresi/imports \
    APP_BACKUP_DIR=/var/lib/foresi/backups \
    APP_LOG_DIR=/var/lib/foresi/log \
    XDG_DATA_HOME=/var/lib/foresi/caddy/data \
    XDG_CONFIG_HOME=/var/lib/foresi/caddy/config \
    SERVER_NAME=:80 \
    FORESI_MIGRATE=auto \
    FORESI_BACKUP_BEFORE_MIGRATE=1

COPY --from=builder --exclude=var --exclude=config/packages /app /app
COPY --from=builder --chown=www-data:www-data /app/var /app/var
COPY --from=builder --chown=www-data:www-data /app/config/packages /app/config/packages

RUN <<-'EOF'
	# Debian's own copy of a library wins; the rest are found through the linker cache, which
	# a binary with file capabilities still reads (it ignores LD_LIBRARY_PATH).
	multiarch="$(uname -m)-linux-gnu"
	for lib in /usr/lib/foresi/*; do
		[ ! -e "/usr/lib/$multiarch/${lib##*/}" ] || rm "$lib"
	done
	echo /usr/lib/foresi > /etc/ld.so.conf.d/foresi.conf
	ldconfig
	setcap cap_net_bind_service=+ep /usr/local/bin/frankenphp
	apt-get purge -y --auto-remove libcap2-bin
	mkdir -p /var/lib/foresi/share /var/lib/foresi/imports /var/lib/foresi/backups \
		/var/lib/foresi/log /var/lib/foresi/sessions /var/lib/foresi/caddy/data /var/lib/foresi/caddy/config
	chown -R www-data:www-data /var/lib/foresi
	find / -xdev -perm /6000 -type f -exec chmod a-s {} + 2>/dev/null || true
	php -v
	frankenphp version
EOF

VOLUME /var/lib/foresi

WORKDIR /app

# www-data, by number, so a runtime can check runAsNonRoot.
USER 33

EXPOSE 80 443 443/udp

ENTRYPOINT ["foresi"]
CMD ["web"]

# The checks of /health, from the shell: database, worker beat, schedule tick, disk.
HEALTHCHECK --interval=60s --timeout=30s --start-period=300s --retries=3 CMD ["foresi", "health"]

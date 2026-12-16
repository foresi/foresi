#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
#
# Starts the application for the end-to-end tests: one fresh SQLite database per world of
# tests/e2e/seed.php (var/e2e/<world>.db, one organisation each), migrated once, copied and
# seeded, served by the PHP built-in server, which picks the world of each request in
# tests/e2e/world.php. It never touches the development database. Run from the repository
# root by Playwright.
set -euo pipefail

port="${E2E_PORT:-8099}"

export APP_ENV=e2e
export APP_DEBUG=1
# A fixed key for sealing mail server passwords in the browser tests only; never a real one.
export MAIL_SECRET_KEYS="e2e1:ZTJlLW9ubHktbWFpbC1rZXktbmV2ZXItZm9yLXVzZSE="
# The seeded users have no two-factor sign-in; the browser tests do not enrol them.
export APP_REQUIRE_2FA=false
# The inbound address template of bank mail; example.com, so nothing is ever delivered.
export MAIL_INBOUND_ADDRESS="bank+{token}@example.com"
# The receiving server whose Authentication-Results the seeded bank mail carries.
export MAIL_INBOUND_TRUSTED_AUTHSERV="mx.example.com"
# The secret of the relay's webhook, so the inbox spec can post a mail as a relay would; a throwaway, never a real one.
export INBOUND_WEBHOOK_SECRET="e2e-inbound-webhook-secret"
# The seed posts its bank mail as a relay would, through the webhook's channel.
export INBOUND_WEBHOOK_TRUSTED_AUTHSERV="mx.example.com"
# The seeded firms are Czech, so the instance's zone is Prague. A seed that counts its due
# dates before it creates a firm would otherwise get UTC, the zone of an instance without
# one, and between 23:00 and 24:00 UTC its today is the day before the application's.
export APP_TIMEZONE="Europe/Prague"
# The instance's address: passkeys belong to its host and are accepted only from it. WebAuthn needs
# a host name, not an IP address, so the passkey spec opens the server as localhost on this port.
export DEFAULT_URI="http://localhost:${port}"

# Fresh state: the login throttle and the registry cache live in the file cache.
rm -rf var/cache/e2e var/e2e
mkdir -p var/e2e
# Migrated once, into the template every world starts from.
E2E_WORLD=template php bin/console doctrine:migrations:migrate --no-interaction --quiet
# The default views of the lists, as the deploy stores them (app:views:sync).
E2E_WORLD=template php bin/console app:views:sync --no-interaction --quiet
worlds="$(php tests/e2e/seed.php --worlds)"
for world in ${worlds}; do
  cp var/e2e/template.db "var/e2e/${world}.db"
done
rm var/e2e/template.db
# The worlds side by side, four at a time; each is its own database. The seeded firms are
# Czech: PHP's own today is the firms' today, also after midnight in Prague while the CI
# server is still on the day before in UTC.
printf '%s\n' ${worlds} | xargs -P 4 -I '{}' env E2E_WORLD='{}' php -d date.timezone=Europe/Prague tests/e2e/seed.php

export PHP_CLI_SERVER_WORKERS=4
# auto_prepend_file: tests/e2e/world.php picks the world's database for each request.
# variables_order=EGPCS: the built-in server otherwise hides APP_ENV from Symfony, which then
# falls back to the dev environment and the developer database. display_errors=0 as in production:
# the warning of a form past max_input_vars must not reach the page before the headers.
exec php -d date.timezone=Europe/Prague -d auto_prepend_file=tests/e2e/world.php -d variables_order=EGPCS -d display_startup_errors=0 -d display_errors=0 -S "127.0.0.1:${port}" -t public public/index.php

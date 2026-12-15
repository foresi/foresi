# Standalone binary (preview)

Foresi as one executable file for a Linux server: FrankenPHP, PHP 8.4 and the
application with every module, in one binary per architecture. It serves the web
with automatic HTTPS and runs the worker, so a server needs no PHP, web server or
Composer. With SQLite it needs nothing else at all.

> **Preview.** Every release carries the binary, and it is built every night and
> checked with SQLite, with PostgreSQL and with the systemd units below, but the way
> it is installed may still change. It stays a preview until it has passed a month
> of nightly checks. For production, follow [operations](operations.md) or
> [Docker](docker.md).

## What you get

- `foresi-VERSION-linux-x86_64` and `foresi-VERSION-linux-aarch64`, about 300 MB,
  with a `.sha256` file next to each.
- Linux with glibc 2.28 or newer: Debian 10, Ubuntu 20.04, RHEL 8 or later. There
  is no musl (Alpine) or macOS build; to try Foresi on a Mac, follow
  [development](development.md).
- FrankenPHP 1.14.1 in classic mode (each request boots the application, as with
  PHP-FPM) and PHP 8.4 with the extensions Foresi needs, including `pdo_pgsql` and
  `pdo_sqlite`.
- The default language is English. It is set when the application is built
  ([the default language](operations.md#the-default-language)), so another
  default needs your own build with `config/packages/foresi.yaml` in it.

The binary is used like this:

```bash
foresi php-cli bin/console app:upgrade          # bring the database to this version
foresi php-server --domain foresi.example.com   # serve it, with automatic HTTPS
foresi php-cli bin/console messenger:consume …  # the worker
```

`php-cli` runs a relative script such as `bin/console` from the working directory
when it exists there, and from the embedded application otherwise, so do not run it
from a Foresi checkout. The units and `foresi-console` run in `/var/lib/foresi`.

## Get the binary

Download it from the [release](https://github.com/foresi/foresi/releases) you want:
`foresi-VERSION-linux-x86_64` or `foresi-VERSION-linux-aarch64`, with its
`.sha256`. The release notes list the SHA-256 sums too. Check the file against its
checksum and that the Release workflow of this repository built it:

```bash
sha256sum -c foresi-VERSION-linux-x86_64.sha256
gh attestation verify foresi-VERSION-linux-x86_64 --repo foresi/foresi
```

The binary is signed with the same provenance as the source archive of the release
([verifying a release](../SECURITY.md#verifying-a-release)). When one run of the
Release workflow publishes several releases at once, only the newest carries the
binaries; and when building or checking them fails, the release is published
without them and its notes say so. The newest successful run of the
[Binary workflow](https://github.com/foresi/foresi/actions/workflows/binary.yml) has
the binary of `main` every night, as the artifacts `foresi-binary-x86_64` and
`foresi-binary-aarch64` (kept 7 days; GitHub asks you to sign in to download them).

Or build it yourself on a Linux machine of the same architecture with git, PHP 8.4
with Composer, and Docker:

```bash
ops/binary/build.sh dist
```

The first build compiles PHP and its libraries and takes a long time; the job
summary of the workflow shows how long. Keep `WORK_DIR` between builds to reuse
what was compiled.

## Install

As root, on the server:

1. Create the user that runs Foresi and install the binary and its console helper
   (from `ops/binary/` of the same version):

   ```bash
   useradd --system --home-dir /var/lib/foresi --shell /usr/sbin/nologin foresi
   install -m 0755 foresi-*-linux-x86_64 /usr/local/bin/foresi
   install -m 0755 foresi-console /usr/local/bin/foresi-console
   ```

2. Write the configuration. Copy `ops/binary/foresi.env.example` to
   `/etc/foresi/foresi.env` (mode `0600`) and fill it in: the domain, the secrets
   and the database. Every variable is in the
   [environment reference](reference/environment.md). Copy
   `ops/binary/foresi.ini`, the PHP settings, to `/etc/foresi/php.d/foresi.ini`.

   ```bash
   install -d -m 0755 /etc/foresi /etc/foresi/php.d
   install -m 0600 foresi.env.example /etc/foresi/foresi.env
   install -m 0644 foresi.ini /etc/foresi/php.d/foresi.ini
   ```

3. Choose the database:
   - **PostgreSQL 17** for production. Create the role and the database as in
     [operations](operations.md#first-install), and install the PostgreSQL client of
     the same major version: `app:upgrade` dumps the database with `pg_dump`
     before migrations (set `PG_DUMP` if it is not on the path).
   - **SQLite** for a trial or a small firm: `DATABASE_URL=sqlite:////var/lib/foresi/foresi.db`.
     It allows one writer, so run exactly one worker.

4. Install the systemd units from `ops/systemd/` and start them:

   ```bash
   install -m 0644 foresi-binary-web.service foresi-binary-worker.service /etc/systemd/system/
   systemctl daemon-reload
   systemctl enable --now foresi-binary-web foresi-binary-worker
   ```

   `foresi-binary-web` runs `app:upgrade` before it serves, which creates the
   tables on the first start. `foresi-binary-worker` starts after it. With
   `FORESI_SERVER_ARGS=--domain foresi.example.com` the web unit binds ports 80 and
   443 and gets a certificate from Let's Encrypt; the domain must point at the
   server.

5. Create the first owner. `foresi-console` runs a console command as the units do,
   with their user and environment:

   ```bash
   foresi-console app:user:create owner@example.com owner
   ```

   Then sign in at the domain and create the firm.

### Behind a reverse proxy

Set `FORESI_SERVER_ARGS=--listen 127.0.0.1:8080`, let the proxy terminate HTTPS and
pass to `127.0.0.1:8080`, and set `SYMFONY_TRUSTED_PROXIES=127.0.0.1`. The proxy
must allow requests of 600 seconds and bodies of 50 MB, as in
[operations](operations.md).

## Where things are

| Path | What |
| --- | --- |
| `/usr/local/bin/foresi` | The binary |
| `/etc/foresi/foresi.env` | Settings and secrets, read by both units |
| `/etc/foresi/php.d/foresi.ini` | PHP settings |
| `/var/lib/foresi/share` | The data of the firm (`APP_SHARE_DIR`): documents, images, mail |
| `/var/lib/foresi/imports` | Uploaded import files |
| `/var/lib/foresi/backups` | The dumps `app:upgrade` takes before migrations, the newest three |
| `/var/lib/foresi/log` | The application log ([logging](logging.md)) |
| `/var/lib/foresi/caddy` | Caddy's certificates and keys |
| `/var/lib/foresi/app` | The application, unpacked by the binary on start, one directory per version |

The units keep their output in the journal: `journalctl -u foresi-binary-web` and
`journalctl -u foresi-binary-worker`.

## Upgrade

1. Read the [upgrade notes](upgrading.md#upgrade-notes-by-version) of every version
   in between.
2. Replace the binary and restart the web unit; the worker restarts with it:

   ```bash
   install -m 0755 foresi-*-linux-x86_64 /usr/local/bin/foresi
   systemctl restart foresi-binary-web
   ```

   The web unit runs `app:upgrade` first: it takes the upgrade lock, refuses a
   database that a newer Foresi migrated, dumps the database into
   `/var/lib/foresi/backups` when migrations are pending, migrates, and syncs the
   default views. See [the upgrade command](upgrading.md#the-upgrade-command).
3. When the new version runs, remove the directories of the old versions from
   `/var/lib/foresi/app`: the binary unpacks each version into its own
   `frankenphp_*` directory and never removes the old ones.

To go back, install the previous binary. If the upgrade ran migrations, the
previous version refuses the database; restore the dump of
`/var/lib/foresi/backups` first, as in
[operations](operations.md#restore-a-pre-migrate-dump).

## Backups

Back up the database and `/var/lib/foresi/share` and `/var/lib/foresi/imports`.
`ops/backup.sh` does it as described in [operations](operations.md#backups) when
you set `SHARED_DATA_DIRS="/var/lib/foresi/share /var/lib/foresi/imports"`; with
SQLite, stop the units or use `sqlite3 foresi.db ".backup …"` for a consistent copy.
Keep `/etc/foresi/foresi.env` too: without `APP_SECRET` and `MAIL_SECRET_KEYS` the
links already sent and the saved mail passwords are lost.

## How the binary is built and checked

`ops/binary/build.sh` prepares the application as a deploy does
(`composer install --no-dev`, the assets compiled), then runs FrankenPHP's
`static-builder-gnu` image, pinned by digest, which compiles PHP 8.4, its
libraries and FrankenPHP and embeds the application. No cache is built in: the
binary warms it on its first start, where it unpacked the application.

The [Release workflow](https://github.com/foresi/foresi/blob/main/.github/workflows/release.yml)
builds both architectures for every release, each on its own runner, before the
release is published. It checks each binary with `ops/binary/smoke.sh`
(app:upgrade, `/health`, the sign-in page and the worker, on SQLite and on
PostgreSQL 17) and attests the binaries together with the source archive. It
compiles PHP from scratch each time, which takes 20 to 35 minutes: it does not
reuse a cache another workflow could have written into a signed binary. So each
release appears 20 to 35 minutes after its merge, later than a release without
the binary. The build must fit the release's 60-minute job limit.

The [Binary workflow](https://github.com/foresi/foresi/blob/main/.github/workflows/binary.yml)
builds `main` every night with a warm cache, records the build time in the job
summary, and checks the binaries with `ops/binary/smoke.sh` and with
`ops/binary/systemd-check.sh` (the units and `foresi-console`, installed on the
runner as above).

Known limits of the preview:

- The builder downloads the newest nightly of static-php-cli, which FrankenPHP's
  build script does not pin, so two builds of one commit may differ.
- Worker mode is off, as in every Foresi installation, until the application has
  been audited for state kept between requests.

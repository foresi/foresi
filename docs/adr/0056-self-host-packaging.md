# 56. Self-host packaging

* Status: accepted
* Date: 2026-12-14
* Amends: [Operations](../operations.md), [Upgrading](../upgrading.md)

## Context and problem statement

Foresi installs one way today: a server with PHP 8.4 and its extensions, Composer, PostgreSQL, a web server with PHP-FPM and a supervisor, and `ops/deploy.sh` building each release on it. That suits an operator who runs servers, and nobody else. Comparable self-hosted business applications (Akaunting, Invoice Ninja, Kimai, Nextcloud, Firefly III, Dolibarr) all ship a container image, and a trial on a laptop should not need a server at all.

An upgrade is several steps spread over two shell scripts, `ops/deploy.sh` and `ops/ploi-deploy.sh.example`: rename the history of renamed modules, check the migration history, dump the database, migrate, sync the default views. A container cannot run either script, and nothing stops a second container from migrating at the same moment, or an older release from running against a database a newer one migrated.

A release is published several times a day, and an instance skips versions as a matter of course, so whatever runs an upgrade must be safe to run on any gap and any number of times.

## Decision drivers

* One way to upgrade, whatever runs Foresi: the deploy script, Ploi, a container or a binary.
* Two processes that start together never migrate one database twice.
* A database is never run by code older than the code that migrated it.
* A migration that goes wrong can be undone without a backup system of its own.
* A server whose environment predates a new setting keeps working.
* The release stays what it is: every module, signed, with its SBOM.

## Considered options

For the package:

* **A runtime base image** that applications build on: flexible, but two images to publish and keep secure before a second application needs it.
* **One image with every module** (chosen), the same content as the release tarball, and the same Dockerfile in the skeleton for an application that builds its own.

For migrations when a container starts:

* **Explicit**: the web container refuses to start with pending migrations and an operator runs the upgrade. Nothing changes without an action, but every upgrade is a two-step chore.
* **Automatic** (chosen): the web container runs the upgrade when it starts and the worker waits until the database is up to date, as most of the compared applications do, with the lock, the downgrade refusal and the dump they lack.

## Decision outcome

### The upgrade command

`bin/console app:upgrade` runs every step of an upgrade, and everything else calls it: `ops/deploy.sh`, the Ploi script, the image and the binary. In order:

1. In the prod environment, the required settings must be set.
2. **The upgrade lock.** A PostgreSQL advisory lock, so containers and hosts that start together see it whatever their file systems are; a file lock in the share directory with SQLite, which lives on one host. A second upgrade waits up to `--lock-timeout` seconds and then gives up without changing anything. The lock goes with the process.
3. `app:migrations:rename`, then the check of `app:migrations:rebase`: a database still on the global history is left alone with exit code 2.
4. **No downgrade.** A database that executed a migration of an installed module that this code does not have was migrated by a newer Foresi: the command refuses and changes nothing. A migration of a module that is no longer installed does not count.
5. **A dump first.** When migrations are pending on a database that has executed any, it is dumped into `var/backups` (`APP_BACKUP_DIR`): `pg_dump` in its custom format, or a consistent copy of an SQLite database by `VACUUM INTO`, named `pre-migrate-<from>-<to>` after the newest migration before and after, the newest three kept. `--no-backup` leaves it out where the volume is snapshotted. It needs no restic.
6. The pending migrations in one transaction, all of them or none, then `app:views:sync`.

Running it again changes nothing. A deploy of an older release onto a newer database now stops before it switches; going back is `ops/rollback.sh`, which runs no migration.

### Settings

Every environment variable the application reads has a default in the container (an `env(NAME)` parameter), or it is required: `APP_SECRET`, `DATABASE_URL`, `DEFAULT_URI` and `MAIL_SECRET_KEYS`, and `WEBHOOK_SECRET_KEYS` where Webhooks is installed. The required ones are marked in `.env` and in [the environment](../reference/environment.md), and `app:upgrade` stops without them. A test compiles the production container and holds every variable to one or the other. A default only in `.env` is not enough: a server whose environment predates the variable fails every request that reads it, which happened with `APP_PASSWORD_BREACH_CHECK` in 0.13.59.

### The image

* One image, `ghcr.io/foresi/foresi`, with every module, built from each release tag. The skeleton gets the same Dockerfile.
* FrankenPHP on Debian, pinned by digest, PHP 8.4, in classic mode; worker mode is a switch, off, until an audit of state between requests and a performance measurement.
* Non-root, with automatic HTTPS for a domain name.
* Roles `web` and `worker` from the same image, with no supervisord and no cron: the schedule runs in the worker. `web` runs `app:upgrade` when it starts; `worker` waits for `doctrine:migrations:up-to-date`.
* One data volume for the share, import and backup directories and the web server's certificates.
* Settings from the environment, with `NAME_FILE` for secrets. The container refuses to start without the required settings and never generates a secret. The first owner is created with `app:user:create`; there are no default credentials.
* Published to the GitHub Container Registry only, as `X.Y.Z`, `X.Y` and `latest`, for amd64 and arm64, after a smoke test of its digest, with build provenance and an SBOM attested to it, as the release tarball is.

### The binary

A standalone FrankenPHP binary with the application embedded, for Linux amd64 and arm64, is a preview. It is built every night with its build time measured and joins the release once its build fits the 60-minute job limit; with SQLite it is a trial without dependencies. The release builds it from scratch, without a cache another workflow could have written into a signed binary, so each release appears 20 to 35 minutes later than without it.

### Consequences

* Good: one command, one set of rules, and the same upgrade on a server, on Ploi and in a container.
* Good: the lock, the refusal and the dump close the three ways an automatic upgrade loses data.
* Good: a new setting can no longer take down a server that does not know it.
* Bad: the dump needs `pg_dump` of the server's major version next to PHP; `PG_DUMP` names it where the path has another.
* Bad: the pre-migrate dump sits on the same disk as the database. It is the way back from a migration, not a backup; `ops/backup.sh` or volume snapshots stay the backup.

## Open questions

* Worker mode on by default, after the audit of state between requests.
* A runtime base image, once a second application needs one.
* SLSA build level 3 through a reusable workflow; a Helm chart.

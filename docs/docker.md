# Docker

How to run Foresi from its container image: install with Docker Compose, the settings of
the image, upgrades, backups, running behind a reverse proxy and checking where an image
comes from. The other way to run Foresi, building releases on the server, is in
[Operations](operations.md); everything there about the application itself (the
[environment variables](reference/environment.md), the [worker](operations.md#the-worker),
[monitoring](operations.md#monitoring)) holds for the image too.

Every release publishes the image `ghcr.io/foresi/foresi` for linux/amd64 and linux/arm64,
tagged with its version (`0.13.57`), its minor version (`0.13`) and `latest`. Its release
notes name the digest. When one run of the release workflow publishes several releases at
once, only the newest gets an image, and the notes of a release whose image failed say so.

The examples use `/srv/foresi` as the directory of the compose file and
`foresi.example.com` as the public address. Change them to yours.

## What the image is

- **The whole application.** Every module of the release, the same set as the release
  tarball, built from the release tag. An application that wants other modules builds its
  own image from the same `Dockerfile`: see [Build an application's image](#build-an-applications-image).
- **One server process.** [FrankenPHP](https://frankenphp.dev) (Caddy with PHP 8.4 built in)
  serves the files and runs PHP, so there is no nginx and no PHP-FPM. It gets certificates
  from Let's Encrypt by itself. PHP runs in classic mode, a fresh application for every
  request as with PHP-FPM.
- **Roles, not a supervisor.** The same image runs as `web` (the default) or `worker`, one
  role per container. The worker consumes the queues and runs the schedule, so no cron is
  needed.
- **Not root.** It runs as uid 33 (`www-data`). The server may still bind ports 80 and 443.
- **One data volume**, `/var/lib/foresi`, for everything the application writes:

  | Directory | What is in it |
  | --- | --- |
  | `share/` | Uploads, sent documents, inbound mail, attachments, logos and photos (`APP_SHARE_DIR`) |
  | `imports/` | Uploaded import files (`APP_IMPORT_DIR`) |
  | `backups/` | The dumps `app:upgrade` takes before it migrates (`APP_BACKUP_DIR`) |
  | `log/` | The application log, one JSON object per line (`APP_LOG_DIR`, see [Logging](logging.md)) |
  | `sessions/` | Sign-in sessions, so a new container signs nobody out |
  | `caddy/` | Certificates and the state of the web server |

  Everything else is in the database. The image itself holds no data: it can be replaced at
  any time. The paths are compiled into the image, so `APP_SHARE_DIR` and `APP_LOG_DIR`
  cannot be changed when a container runs; mount the volume at `/var/lib/foresi`.

## Install with Docker Compose

You need a Linux server with Docker Engine and the Compose plugin, a domain whose DNS points
at the server, and ports 80 and 443 open. The [`compose.yaml`](../compose.yaml) of the
repository runs three containers: `web`, `worker` and `postgres` (PostgreSQL 17).

1. Put `compose.yaml` in `/srv/foresi` and write the public host into `/srv/foresi/.env`:

   ```bash
   sudo mkdir -p /srv/foresi && cd /srv/foresi
   sudo curl -fsSLo compose.yaml https://raw.githubusercontent.com/foresi/foresi/main/compose.yaml
   echo 'FORESI_HOST=foresi.example.com' | sudo tee .env
   ```

   `.env` takes the other settings of `compose.yaml` too: `FORESI_IMAGE` (the image and tag,
   see [Upgrade](#upgrade)), `FORESI_DEFAULT_LANGUAGE`, `APP_TIMEZONE`, `SYSTEM_MAIL_FROM`
   and `SERVER_NAME`.

2. Create the secrets, one file each in `secrets/`. Keep a copy of them with your backups:
   without `APP_SECRET` every link already e-mailed stops working, and without
   `MAIL_SECRET_KEYS` the mail passwords and the two-factor secrets cannot be read.

   ```bash
   sudo install -d -m 700 secrets && cd secrets
   umask 022
   password=$(openssl rand -hex 24)
   printf '%s' "$password" | sudo tee postgres_password >/dev/null
   printf 'postgresql://foresi:%s@postgres:5432/foresi?serverVersion=17&charset=utf8' "$password" | sudo tee database_url >/dev/null
   openssl rand -hex 32 | sudo tee app_secret >/dev/null
   echo "k1:$(openssl rand -base64 32)" | sudo tee mail_secret_keys >/dev/null
   echo "k1:$(openssl rand -base64 32)" | sudo tee webhook_secret_keys >/dev/null
   cd ..
   ```

   The directory is closed to other users of the server; the files are readable, because
   Compose mounts them into the containers as they are, and the containers do not run as root.

3. Start it:

   ```bash
   sudo docker compose up -d
   ```

   The `web` container waits for the database, creates the tables (`app:upgrade`), gets a
   certificate for `FORESI_HOST` and serves. The `worker` container waits until the tables
   exist. `sudo docker compose logs -f web` shows the progress.

4. Create the first user, an owner. It asks for a display name and a password:

   ```bash
   sudo docker compose run --rm web bin/console app:user:create owner@example.com owner
   ```

   The image has no default user and no admin password in its settings. Further people are
   invited from the application.

5. Open `https://foresi.example.com`, sign in and set up two-factor sign-in. Then set up a
   [system mailer](operations.md#environment-variables) (`SYSTEM_MAILER_DSN`), without which
   no invitation can be sent, and [backups](#backups).

Every console command runs the same way, in a new container of the image:
`sudo docker compose run --rm web bin/console <command>`. In a running container use
`sudo docker compose exec web foresi bin/console <command>`: `foresi` is the entrypoint,
which reads the `*_FILE` secrets first.

## Settings of the image

The application reads the [environment variables](reference/environment.md) as on any
server. Set them in the `environment` of both services in `compose.yaml` (the `x-foresi`
block holds those they share). The image adds these:

| Variable | Default | What it does |
| --- | --- | --- |
| `SERVER_NAME` | `:80` (`FORESI_HOST` in `compose.yaml`) | The address the server answers for. A domain, such as `foresi.example.com`, turns on HTTPS with a certificate from Let's Encrypt on ports 80 and 443. `:80` serves plain HTTP, [behind a proxy](#behind-a-reverse-proxy). |
| `FORESI_MIGRATE` | `auto` | `auto`: the `web` container runs `app:upgrade` before it serves. `off`: it serves without; run `docker compose run --rm web upgrade` yourself first. |
| `FORESI_BACKUP_BEFORE_MIGRATE` | `1` | `0`: `app:upgrade` migrates without dumping the database first, such as where the volumes are snapshotted. |
| `FORESI_DEFAULT_LANGUAGE` | `en` | The [default language](operations.md#the-default-language) of the instance, such as `cs`. The image is built in English; another language rebuilds the cache once when the container starts, which takes a few seconds. |
| `<NAME>_FILE` | – | Reads `<NAME>` from a file, as Docker and Compose secrets are given: `APP_SECRET`, `DATABASE_URL`, `MAIL_SECRET_KEYS`, `WEBHOOK_SECRET_KEYS`, `AI_READER_API_KEY`, `SYSTEM_MAILER_DSN`, `OPERATOR_MAILER_DSN` and `MAIL_INBOUND_PASSWORD`. Setting both forms is an error. |
| `FRANKENPHP_CONFIG`, `CADDY_GLOBAL_OPTIONS`, `CADDY_EXTRA_CONFIG`, `CADDY_SERVER_EXTRA_DIRECTIVES` | empty | Lines added to the [Caddyfile](../docker/Caddyfile) of the image. |

- **Required.** A container does not start without `APP_SECRET`, `MAIL_SECRET_KEYS`,
  `DEFAULT_URI` and `DATABASE_URL`, and it names the command that makes each secret. It
  never generates one.
- **`MCP_ALLOWED_HOSTS`** is the host of `DEFAULT_URI` unless it is set.
- **SQLite** works for a small installation with one worker: set `DATABASE_URL` to
  `sqlite:////var/lib/foresi/foresi.db`, so that the database is on the data volume, and
  drop the `postgres` service. PostgreSQL is the production database.
- **PHP** has the limits [Operations](operations.md#web-server) asks for: 50 MB uploads,
  512 MB of memory and ten minutes per request for the accountant pack.
- **Worker mode** of FrankenPHP (`FRANKENPHP_CONFIG="worker ./public/index.php"`) keeps the
  application in memory between requests. It is off and not supported yet: Foresi has not
  been checked for state that one request could leave to the next.

### Health

The image's `HEALTHCHECK` runs `bin/console app:health` every minute in each container: the
database, the worker's beat, the schedule's tick, the failed messages and the disk, as
`/health` reports them ([Monitoring](operations.md#monitoring)). A container is unhealthy
when the installation is down, so a `web` container without a running worker turns unhealthy
after a few minutes. `sudo docker compose ps` shows the state.

## Upgrade

Read the [upgrade notes](upgrading.md) of the versions between yours and the new one first.
Then:

```bash
cd /srv/foresi
sudo docker compose pull
sudo docker compose up -d
```

Compose replaces the containers. The new `web` container runs `app:upgrade` before it serves:

1. It takes a lock in the database, so a second `web` container waits instead of
   migrating twice.
2. It refuses a database that a newer Foresi has migrated, and stops without changing it:
   run that version again, or restore its backup.
3. When migrations are pending, it dumps the database into
   `/var/lib/foresi/backups/pre-migrate-<from>-<to>.dump` and keeps the last three.
4. It runs the migrations in one transaction, all of them or none, and stores the default
   views of the modules.

The `worker` container waits until the database is up to date and then starts consuming; the
old worker stopped with its container. If `app:upgrade` fails, the `web` container stops with
the reason in its log (`sudo docker compose logs web`) and the database is as it was.

**Pin the version.** `latest` moves with every release. In production set
`FORESI_IMAGE=ghcr.io/foresi/foresi:0.13` in `.env` to take the patch releases of one minor
version, or the full `0.13.57`, or a digest (`ghcr.io/foresi/foresi@sha256:…`), which never
changes.

**Back.** Going back to an older image works only while no migration ran. After one, restore
the dump: see [Restore](#restore).

This path is tested after every push to main and each night, on amd64 and arm64, by the
[Docker image (full) workflow](https://github.com/foresi/foresi/actions/workflows/image-full.yml).
It seeds the image of the previous release and starts this image on the same volumes. It
then checks that the data reads the same and that the old image refuses the migrated database.

## Backups

Back up the database and the data volume together: a sent document, a bank e-mail or an
attachment on the volume is referred to by a row in the database and checked against its
hash. Keep the `secrets/` directory with them.

The database, as a dump in PostgreSQL's custom format:

```bash
cd /srv/foresi
sudo docker compose exec -T postgres pg_dump -U foresi -Fc foresi > foresi-$(date +%F).dump
```

The data volume, as a tar file, from a container that mounts it:

```bash
sudo docker compose run --rm --no-deps --user 0 -v "$PWD:/backup" --entrypoint tar web \
  -czf /backup/foresi-data-$(date +%F).tar.gz -C /var/lib/foresi share imports
```

Copy both files off the server, and run the two commands every night (a systemd timer or
cron on the host). The dumps of `app:upgrade` in `backups/` are a safety net for one
upgrade, not a backup: they live on the same volume. For longer retention and point in time
recovery, the restic and pgBackRest setup of [Operations](operations.md#backups) works
against the `postgres` container and the volume's directory on the host
(`docker volume inspect foresi_foresi-data`).

### Restore

1. Stop the application, keep the database running:

   ```bash
   sudo docker compose stop web worker
   ```

2. Load the dump into an empty database, either a nightly dump or a
   `pre-migrate-<from>-<to>.dump` of `app:upgrade`:

   ```bash
   sudo docker compose exec -T postgres dropdb -U foresi foresi
   sudo docker compose exec -T postgres createdb -U foresi -O foresi foresi
   sudo docker compose exec -T postgres pg_restore -U foresi --no-owner -d foresi < foresi-2026-12-14.dump
   ```

   A `pre-migrate` dump is in the volume; copy it out first with
   `sudo docker compose cp web:/var/lib/foresi/backups/pre-migrate-<from>-<to>.dump .`
   while the container exists.

3. Restore the files from the same night, then set `FORESI_IMAGE` to the version the dump
   belongs to (`<from>` for a pre-migrate dump) and start:

   ```bash
   sudo docker compose run --rm --no-deps --user 0 -v "$PWD:/backup" --entrypoint tar web \
     -xzf /backup/foresi-data-2026-12-14.tar.gz -C /var/lib/foresi
   sudo docker compose up -d
   ```

## Behind a reverse proxy

When another server already ends TLS for the host (Traefik, nginx, a load balancer or
Cloudflare), let it pass plain HTTP to the `web` container:

- Set `SERVER_NAME=:80` in `.env`, so the container serves HTTP and asks for no certificate.
- Publish the port only to the proxy, such as `127.0.0.1:8080:80` instead of the three
  `ports` of `compose.yaml`, or put the proxy on the same Docker network and publish nothing.
- Set `SYMFONY_TRUSTED_PROXIES` to the proxy's addresses (`REMOTE_ADDR` when only the proxy
  can reach the container), so the application sees the client's address and that the
  request came over HTTPS. Without it, sign-in throttling counts the proxy as one client and
  no `Strict-Transport-Security` is sent.
- Keep `DEFAULT_URI` on the public `https://` address.
- Let requests take up to ten minutes and bodies up to 50 MB, as the accountant pack and
  uploads need (`proxy_read_timeout 600s` and `client_max_body_size 50m` in nginx).

## Build an application's image

The official image installs every module. An application that installs only some of them,
or modules of its own, builds its own image from the same `Dockerfile`, `docker/` and
`.dockerignore`. The skeleton of an application has them: in a checkout of this repository,
`bin/skeleton my-foresi` writes it, requiring the newest release of `foresi/core` and
`foresi/ui` from Packagist, and `packages/skeleton/` holds the files that are the
application's own. Docker builds the image from the application's `composer.json` and
`composer.lock`, so commit the lock: the image has exactly the modules it lists, with their
migrations, screens and settings, and nothing of a module it leaves out. A module of the
application's own in `modules/`, as a path repository, is built into the image the same way.

```bash
bin/skeleton ../my-foresi
cd ../my-foresi
composer require foresi/work    # the modules of the application
docker build -t my-foresi \
  --build-arg FORESI_VERSION="$(jq -r '.packages[] | select(.name == "foresi/shared") | .version' composer.lock)" \
  --build-arg FORESI_REVISION="$(git rev-parse HEAD)" .
```

- `FORESI_VERSION` is the Foresi release the application installs, which `/health` reports.
  Without it, the image reports the version Composer installed, or the commit.
- `FORESI_REVISION` is the application's commit, written to `/app/REVISION`.
- The skeleton's `.github/workflows/image.yml` builds the image on every pull request. It
  publishes it to the repository's packages on GitHub (`ghcr.io/<owner>/<repository>`) from
  `main` and from every tag `vX.Y.Z`, with BuildKit's build provenance and SBOM. It labels
  the image with the application's repository instead of Foresi's.
- Everything else in this guide holds for the application's image: set `FORESI_IMAGE` to it
  in `.env` and run the same `compose.yaml`. The upgrade, the settings and the backups are
  the same. When the application moves to a new Foresi release (`composer update 'foresi/*'`),
  it builds a new image, and its `web` container runs `app:upgrade` when it starts.
- The base images are pinned by digest in the `Dockerfile`. Take the `Dockerfile` and
  `docker/` of each new Foresi release (`bin/skeleton` writes them), so the application's
  image gets the same base and the same fixes as the official one.

CI builds such an application after every change to what goes into an image, in the
[Application image workflow](https://github.com/foresi/foresi/actions/workflows/application-image.yml).
It writes the skeleton with the modules of the commit, adds `foresi/core`, `foresi/ui` and the
example module of another vendor, `acme/fleet`, from `modules/`, then builds the image and runs
the smoke test of a release against it.

## Check where an image comes from

Every published image is built by the release workflow of `foresi/foresi` from the release
commit, natively on an amd64 and an arm64 runner. Before it gets its tags, the same image,
pulled from the registry by its digest, passes a smoke test on both architectures: it
upgrades an empty database, serves the sign-in page, creates a user and runs the worker.
It carries a signed build provenance (Sigstore, SLSA Build Level 2), as the release tarball
does, and two software bills of materials: the release's own (CycloneDX, the Composer and
JavaScript packages) and the one BuildKit makes of the image's files. With the GitHub CLI:

```bash
gh attestation verify oci://ghcr.io/foresi/foresi:0.13.57 -R foresi/foresi
gh attestation verify oci://ghcr.io/foresi/foresi:0.13.57 -R foresi/foresi \
  --predicate-type https://cyclonedx.org/bom
```

The first checks that the image's digest was built by a workflow of the repository and
prints the commit and the workflow; the second checks the release's SBOM. Each release note
lists the digest of its image; compare it with
`docker buildx imagetools inspect ghcr.io/foresi/foresi:0.13.57`. BuildKit's provenance and
SBOM are in the registry too: `docker buildx imagetools inspect --format '{{json .SBOM}}'
ghcr.io/foresi/foresi:0.13.57`. An image you built yourself has no attestation.

# Operations

How to run Foresi on a server of your own: requirements, configuration, the
layout of releases, the worker and scheduled jobs, deploys and rollbacks,
monitoring, backups and restores, and a checklist for going live. Upgrades
are in [docs/upgrading.md](upgrading.md). To run the container image instead of
building releases on the server, read [docs/docker.md](docker.md). The scripts
named here are in [`ops/`](../ops). Logging is described in
[docs/logging.md](logging.md).

The examples use `/srv/foresi` as the deploy root, `www-data` as the user of
PHP-FPM and the worker, `foresi` as the database and its role, and
`foresi.example.com` as the public address. Change them to yours.

## Requirements

- **PHP 8.4** with the extensions `ctype`, `dom`, `gd`, `iconv`, `intl`, `sodium`
  and `zip`, plus `pdo_pgsql` for PostgreSQL or `pdo_sqlite` for SQLite. OPcache
  is strongly recommended. `composer install` refuses to run without the
  required ones.
- **PostgreSQL 17** for production. SQLite 3.35 or newer works for a small
  installation, but it allows a single writer: run exactly one worker, and keep
  the database file outside the releases.
- Composer 2 and git on the server (the deploy script builds there). No Node is
  needed: the Tailwind binary is downloaded by the bundle on the first build.
- A web server with PHP-FPM (nginx or Apache), HTTPS, and a supervisor for the
  worker (systemd, supervisor or a Ploi daemon).
- For backups: `restic` and the PostgreSQL client tools of the server's major
  version (`pg_dump`, `pg_restore`, `psql`, `createdb`, `dropdb`), and, for
  point-in-time recovery, `pgBackRest`.

## Environment variables

Defaults are in `.env`, which is committed. Set the values of an installation in
`shared/.env.local` (mode `0600`, owned by the application user), or in the
environment of PHP-FPM and the worker; real environment variables win over the
files. Never put a production secret in a committed file.

Every variable, its default and whether it is a secret are listed in the
[environment reference](reference/environment.md), which is generated from the
comments in `.env`. On a server set at least `APP_ENV=prod`, `APP_SECRET`,
`DATABASE_URL`, `DEFAULT_URI` and `MAIL_SECRET_KEYS`. The console commands are in
the [CLI reference](reference/cli.md).

Optionally compile the files into `.env.local.php` for speed with
`composer dump-env prod` in each release; the deploy script does not do it, so
`.env.local` stays the single place to edit.

## The default language

An instance is in English unless you set another default. The default language is the language of the pages before signing in, of the "page X of Y" footer of the PDFs the document templates make, of a user created with `app:user:create`, and of an invitation whose inviter has no language of their own. It must be one of the languages the installed modules offer: English and Czech, and those of any language pack.

To change it, create `config/packages/foresi.yaml` in the application:

```yaml
parameters:
    foresi.default_language: cs
```

The value is read when the container is built, so it cannot be an environment variable: set the file before you build a release and clear the cache after you change it. With `ops/deploy.sh`, keep the file at `shared/config/packages/foresi.yaml`, outside the releases, and name it in `deploy.env`, so that each release links it:

```
SHARED_FILES=".env.local config/packages/foresi.yaml"
```

The Ploi deploy script links `shared/config/packages/foresi.yaml` into the release when the file exists.

## Directory layout

Each deploy builds a complete release next to the live one and then switches a
symlink, so a request never sees half a release:

```
/srv/foresi/
├── current -> releases/20261106120000   # the live release; the web root is current/public
├── releases/
│   ├── 20261105093000/
│   └── 20261106120000/
│       ├── .env.local -> /srv/foresi/shared/.env.local
│       ├── var/cache/                   # per release, built by the deploy
│       ├── var/share -> /srv/foresi/shared/var/share
│       └── var/imports -> /srv/foresi/shared/var/imports
├── shared/
│   ├── .env.local                       # configuration and secrets (0600)
│   └── var/
│       ├── share/prod/                  # firm-images, sent-documents, inbound-mail, idoklad-documents, original-documents, attachments, mcp-sessions
│       │   └── lock/                    # the file locks of this instance (schedule, imports, rate limits)
│       └── imports/                     # uploaded import files
├── repo.git/                            # a mirror of the repository, kept by the deploy
└── deploy.env                           # optional settings of ops/deploy.sh
```

Everything a user created lives in the database and in `shared/var`. A release
can be deleted at any time; `shared/` and the database are what you back up.
The cache stays per release; this also means login throttling and rate limits
start fresh after a deploy.

## First install

1. Install PHP, the extensions, Composer, PostgreSQL 17 and the web server.
2. Create the role and the database:

   ```bash
   sudo -u postgres createuser --pwprompt foresi
   sudo -u postgres createdb --owner foresi --encoding UTF8 foresi
   ```

3. Create the layout and the configuration:

   ```bash
   sudo mkdir -p /srv/foresi/shared/var/share /srv/foresi/shared/var/imports /srv/foresi/shared/var/backups /srv/foresi/releases
   sudo install -m 600 -o www-data -g www-data /dev/null /srv/foresi/shared/.env.local
   sudo chown -R www-data:www-data /srv/foresi
   ```

   Fill `shared/.env.local` with at least `APP_ENV=prod`, `APP_SECRET`,
   `DATABASE_URL`, `DEFAULT_URI`, `MAIL_SECRET_KEYS` and `WEBHOOK_SECRET_KEYS`
   (see the table).
4. Deploy as the application user. The first deploy runs every migration:

   ```bash
   sudo -u www-data /path/to/foresi/ops/deploy.sh v0.5.0
   ```

   On the first deploy the database is empty, so nothing is dumped before
   migrating; set up [backups](#backups) before going live.
5. Create the first user, an owner:

   ```bash
   cd /srv/foresi/current && sudo -u www-data php bin/console app:user:create owner@example.com owner
   ```

   The role is `owner`, `member` (a team member of the staff) or `guest` (someone
   the organisation shares work with, who sees none of its modules). To link
   the contact a person represents, pass its id with `--contact=<id>`; it is
   optional for every role, a guest included, and a team member may pass their
   own person record the same way.

6. Sign in. With `APP_REQUIRE_2FA=true` the first sign-in asks to scan a QR code
   with an authenticator app and to keep the recovery codes. A user who loses
   the phone and the codes is reset by an operator with
   `bin/console app:user:reset-2fa <email>` and enrols again on the next sign-in.
7. Start the [worker](#the-worker) and the [scheduled jobs](#scheduled-jobs),
   then check `/health`.

## The worker

One long-running process handles mail, timed jobs (recurring invoices,
reminders, bank polling, exchange rates), domain events, outbound webhooks,
imports and register checks; see the [background worker](development.md#background-worker). It must
run all the time.

The worker consumes the transports of the installed modules, which
`bin/console app:worker:receivers` prints in the order the worker takes them:
`scheduler_foresi mail events async`, then the transports a module brings
along, then `registry`. The `webhooks` transport belongs to `foresi/webhooks`
and exists only where that module is installed, so the commands below ask for
the list instead of naming it; an instance without webhooks never consumes a
`webhooks` queue. Run the command again after installing or removing a module,
or restart the worker, which asks every time it starts.

With systemd, use [`ops/systemd/foresi-worker@.service`](../ops/systemd/foresi-worker@.service):

```bash
sudo cp ops/systemd/foresi-worker@.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now foresi-worker@1
```

Its `WorkingDirectory` is `/srv/foresi/current`, resolved when the worker
starts, so a worker that restarts after a deploy runs the new release. With
supervisor:

```ini
[program:foresi-worker]
command=/bin/sh -c 'exec /usr/bin/php bin/console messenger:consume $(/usr/bin/php bin/console app:worker:receivers) --memory-limit=256M --time-limit=3600'
directory=/srv/foresi/current
user=www-data
environment=APP_ENV="prod"
numprocs=1
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopwaitsecs=3600
```

Where `foresi/webhooks` is installed, the `webhooks` transport carries one message per delivery attempt, and an attempt may take up to 15 s. The worker takes a transport only while the ones before it are empty, so `webhooks` comes after `async`: a slow receiver never holds up imports or the timed jobs. An installation with many endpoints runs a second worker with `messenger:consume webhooks --memory-limit=256M --time-limit=3600` (another `foresi-worker@` unit or supervisor program with that command) beside the first one; the schedule's `webhook-sweep` (queues lost attempts again) and `webhook-delivery-prune` (deliveries older than 30 days) need the worker consuming `scheduler_foresi` as well. A webhook endpoint may not be in a private, loopback or link-local network, when saved and again when connecting, unless the operator sets `app.webhooks.allow_private_hosts: true` in `config/services.yaml`; the SSRF check and the retry schedule are in [ADR 0031](adr/0031-webhooks.md).

On PostgreSQL more workers may run (`foresi-worker@2`, `numprocs=2`); on SQLite
exactly one. Under **Ploi**, add a daemon (Server › Daemons) with the same
command, the site user, and the site directory as its directory.

### Notification e-mails

People hear about mentions, tasks assigned to them and news on the tasks they
watch in the app's inbox; with `SYSTEM_MAILER_DSN` and `SYSTEM_MAIL_FROM` set,
also by e-mail, through the same system mailer as invitations. Without them the
inbox is the only channel and the notification settings say so; nothing fails.

- A mention or a task assigned to someone is queued on the `async` transport
  with a delay of two minutes (`app.notification_mail_delay`, in seconds, set by
  the Work module and overridable in `config/services.yaml`) and sent only if the inbox row is still
  unread then, so it needs the worker consuming `async` as well as `mail`.
- Everything else goes into a **daily digest**: the job `notification-digest`
  of the schedule runs once an hour in each organisation and sends each person
  their digest at the hour they chose (08:00 by default) in the organisation's
  time zone, at most once a day. It runs only while the worker consumes
  `scheduler_foresi`; a digest missed while the worker was down goes out at the
  next hourly run the same day.
- Each e-mail has a signed link, also in its `List-Unsubscribe` header with
  one-click unsubscribing (RFC 8058), that stops that kind of e-mail without
  signing in; the signature uses `APP_SECRET`, so changing it voids the links
  in e-mails already sent. Links are built on `DEFAULT_URI`, which must be the
  public address of the installation.

Passkeys ([ADR 0059](adr/0059-sign-in-with-a-passkey.md)) belong to the host of
`DEFAULT_URI`, and a passkey is accepted only from that address, never from the
`Host` header of a request. Set it to the https address people open; when it
changes, the passkeys made for the old address stop working and people add new
ones under **Profile > Passkeys**.

Sign-in providers ([ADR 0060](adr/0060-sign-in-with-an-identity-provider.md))
send people back to `DEFAULT_URI` followed by `/login/provider/callback`, the
redirect URI the owner registers at each provider; when `DEFAULT_URI` changes,
register the new one. Their client secrets are sealed with `MAIL_SECRET_KEYS`,
like the bank tokens. Foresi reaches providers only on public addresses, without
following redirects; for a provider on the installation's own network, such as a
Keycloak beside it, set the container parameter
`app.sign_in_providers.allow_private_hosts` to `true`.

## Scheduled jobs

The worker that consumes `scheduler_foresi` runs the timed work of the
application itself, so it needs no cron: once a day it deletes the files of
imports that ended over 30 days ago (`import-purge`), and every 15 minutes it
fails stalled imports and starts queued ones (`import-health`). The commands
`app:import:purge` and `app:import:health` run the same work by hand. What is
left for cron or timers is the local check and the backups:

| When | Command | Why |
| --- | --- | --- |
| every 5 minutes | `bin/console app:health` | optional local check; non-zero exit when down |
| nightly 02:30 | `ops/backup.sh` | database dump and data directories into restic |
| weekly | `ops/restore-check.sh` | proves the latest backup restores |

With cron (`crontab -u www-data -e`); cron mails the output of a failing job to
`MAILTO`, which needs a working local `sendmail`:

```cron
MAILTO=ops@example.com
30 2 * * *   /srv/foresi/current/ops/backup.sh > /dev/null
0 5 * * 0    /srv/foresi/current/ops/restore-check.sh > /dev/null
```

The scripts write their progress to stdout and problems to stderr, so with
`> /dev/null` cron mails only failures. With systemd, the timers in
[`ops/systemd/`](../ops/systemd) do the same; each service has
`OnFailure=foresi-alert@%n.service`, which mails the unit's journal through
`sendmail`. Both scripts also write a status file
(`/var/lib/foresi/backup.status`, `/var/lib/foresi/restore-check.status`) with
the time and `result=ok` or `result=failed`, for a monitoring agent to read: alert
when the result is failed or the time is older than a day (backup) or eight days
(restore check). Errors of the application itself go to its log; see
[docs/logging.md](logging.md).

Where `foresi/moneta` is installed, the timed job `moneta-sync` reads the
accounts of the MONETA connections once an hour. It runs on the worker that
consumes `scheduler_foresi`, so that worker must run all the time, and it needs
`MAIL_SECRET_KEYS`, which seals the tokens the owner enters; without a key a token
is not saved, and a lost key makes the stored tokens unreadable. The warnings to
the owners go out through the system mailer ([Notification e-mails](#notification-e-mails)).
See [MONETA connector](moneta.md).

## Exchange rates

Documents in a foreign currency are converted at the rate of the source the firm
converts at (see [received documents](purchasing.md#foreign-currency)): the one
chosen in Settings → Exchange rates, else the default of the firm's country (the
Czech National Bank for a Czech firm), else the first installed source. The
choice and what each country allows are in [ADR 0046](adr/0046-exchange-rate-sources-and-the-legal-rate.md).
An instance where nobody chose keeps the ČNB, as before.

| Source | Host | Published | The task fetches from |
| --- | --- | --- | --- |
| `cnb`, the Czech National Bank (Czech country module) | `www.cnb.cz` | business days around 14:30 Prague time | 14:35, settled at 15:00 |
| `ecb`, the ECB euro reference rates (built in) | `www.ecb.europa.eu` | TARGET working days around 16:00 CET | 16:10, settled at 17:00 |

The rates are fetched by a timed job of the worker, `exchange-rates`: it ticks
every ten minutes and fetches only the source in use. It does nothing before that
source's time, or once the day has rates, so a missed tick, a late publication and
a failed fetch are all made up by the next tick. The worker therefore must run all
the time and reach the host of the source over HTTPS; a fetch is one request with
a 5 second timeout, and a failure is logged as a warning and retried. Foresi never
switches to another source when one is down. On a day without a publication (a
weekend, a holiday) the rates of the previous publication are stored under that
day once it is settled, so asking for it later is a read. The ECB quotes per 1 EUR;
the rate to CZK is the cross rate through the euro. It reads today from its daily
file and an earlier date from its history of the last 90 days, so a date older
than that has no ECB rate.

The rates are global to the installation, kept in the database per source, and
need no backup of their own. A document keeps the rate it was saved with, so
fetching later or switching the source never changes a recorded document.

To fetch by hand, for a date missed, to check the connection, or to fill another
source before the firm switches to it:

```bash
bin/console app:exchange-rate:fetch                     # today, the source in use
bin/console app:exchange-rate:fetch 2026-11-06          # a date, as YYYY-MM-DD
bin/console app:exchange-rate:fetch --source=ecb        # any installed source
```

It stores the rates of the date and prints how many it stored, of which source
and the day they were published; it exits non-zero when the source gave no usable
answer, and nothing is stored then. Without the fetch, a document in a foreign
currency takes no rate on its own and a rate has to be typed by hand.

## Web server

- **Document root** `/srv/foresi/current/public`, every request that is not a
  file to `index.php`. With nginx pass `$realpath_root` instead of
  `$document_root` to PHP, so PHP-FPM and OPcache see the release directory and
  pick up a new release after the reload:

  ```nginx
  server {
      listen 443 ssl http2;
      server_name foresi.example.com;
      root /srv/foresi/current/public;
      client_max_body_size 50m;

      # Files served by nginx itself, such as /assets/; PHP sets these headers on its own answers.
      location / {
          try_files $uri /index.php$is_args$args;
          add_header X-Content-Type-Options "nosniff" always;
          add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
      }
      location ~ ^/index\.php(/|$) {
          fastcgi_pass unix:/run/php/php8.4-fpm-foresi.sock;
          fastcgi_split_path_info ^(.+\.php)(/.*)$;
          include fastcgi_params;
          fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
          fastcgi_param DOCUMENT_ROOT $realpath_root;
          fastcgi_read_timeout 600s;
          internal;
      }
      location ~ \.php$ { return 404; }
  }
  server { listen 80; server_name foresi.example.com; return 301 https://$host$request_uri; }
  ```

- **PHP-FPM pool** of its own, running as `www-data`, with
  `php_admin_value[upload_max_filesize] = 50M`,
  `php_admin_value[post_max_size] = 50M`, `max_input_vars` of at least `1000`,
  `memory_limit` of `512M` and `request_terminate_timeout = 600`.
  Keep `opcache.validate_timestamps=0` only if every deploy reloads PHP-FPM
  (the deploy script does).
- **Timeouts.** The accountant pack draws every PDF of a period in one request
  and sets its own PHP time limit (30 seconds per document, five minutes to
  close the archive); the web server and PHP-FPM must not cut it off first. Ten
  minutes (`fastcgi_read_timeout 600s`, `request_terminate_timeout = 600`) suit a
  few hundred documents; raise both for more.
- **HTTPS only.** Redirect plain HTTP. The application sends
  `Strict-Transport-Security` itself on every answer over HTTPS (see
  [security headers](#security-headers)); the files nginx serves get it from
  the `location /` above. Public document links and the sign-in assume https.
- **Trusted proxies.** Behind a reverse proxy or load balancer (or Cloudflare),
  set `SYMFONY_TRUSTED_PROXIES` to its addresses so the application sees the
  client's address (for throttling and `/health` limits) and the https scheme.
  Do not trust every address unless PHP is reachable only through the proxy.

### Security headers

The application sets the security headers on every answer it gives (OWASP
Secure Headers Project, OWASP ASVS 5.0 chapter 3.4), so the web server does not
add them again: a second `Content-Security-Policy` would apply as well, and the
stricter of the two would win.

| Header | Value |
| --- | --- |
| `Content-Security-Policy` | `default-src 'self'; script-src 'self' 'nonce-…' 'strict-dynamic'; style-src 'self' 'nonce-…'; style-src-attr 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'` |
| `X-Frame-Options` | `SAMEORIGIN`, for browsers that do not read `frame-ancestors` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `same-origin`: no referrer to other sites, while the application's own requests keep the `Origin` its CSRF check reads |
| `Permissions-Policy` | camera, microphone, location, payment, USB and the other device APIs off; passkeys (Web Authentication) on for the application's own pages only |
| `Cross-Origin-Opener-Policy` | `same-origin` |
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains`, over HTTPS only (`HSTS_MAX_AGE`, `HSTS_INCLUDE_SUBDOMAINS`) |

- **Scripts run only with the nonce** of the answer, a new random value each
  time: the importmap scripts carry it, and Turbo gives it to what it adds. No
  inline script, `eval` or script from another host runs. Style attributes are
  allowed, as the components size and colour with them; style elements need the
  nonce.
- **Pages with stricter rules keep their own.** The public document links, the
  attachments and the calendar feeds set their own policy and referrer policy,
  and those win. In debug, Symfony's error page gets no policy, as it inlines
  its scripts.
- **HTTPS is detected per request.** Behind a reverse proxy that ends TLS, set
  `SYMFONY_TRUSTED_PROXIES`, or the application sees plain HTTP and sends no
  `Strict-Transport-Security`. HSTS is on by default; keep `HSTS_MAX_AGE=0`
  until every address of the host answers over HTTPS, as browsers then refuse
  plain HTTP for the whole `max-age`. Foresi does not ask for HSTS preloading.
- **A module that loads from another host** (an API it calls from the browser,
  a payment form it posts to) adds that host in code, by implementing
  `Foresi\Shared\Application\Http\ContentSecurityPolicySource`; the core
  policy is never edited. It adds `https://` or `wss://` hosts, `'self'`, and
  `data:` or `blob:` for images, media, fonts and workers, to `connect-src`,
  `font-src`, `form-action`, `frame-src`, `img-src`, `media-src`, `script-src`,
  `style-src` or `worker-src`. Keywords such as `'unsafe-inline'`, `*` and bare
  schemes are refused when the container starts.
- **The OAuth consent screen** answers its form with a redirect to the client,
  often a loopback address such as `http://localhost:53682/callback`, and
  browsers check `form-action` on that redirect. Its page alone adds the
  origin of that one redirect URI (or the scheme of a private-use one, such as
  `cursor:`) to `form-action`; every other page keeps `'self'`. An IPv6
  loopback redirect (`http://[::1]:…`) cannot be named in a policy, so a
  client should register `localhost` or `127.0.0.1` instead.
- **Violations** show in the browser console. To collect them, set
  `CSP_REPORT_URI`. The end-to-end tests fail on any violation.

## Deploy

[`ops/deploy.sh`](../ops/deploy.sh) deploys a git ref (a tag such as `v0.5.0`, a
branch or a commit) as the application user:

```bash
sudo -u www-data /srv/foresi/current/ops/deploy.sh v0.5.0
```

It fetches the ref into a mirror, exports it into `releases/<timestamp>`, links
the shared files, runs `composer install --no-dev --optimize-autoloader`,
checks that every installed module is written for this release's module API
(`app:modules:check`, which names each one that is not), `importmap:install`, `tailwind:build --minify`, `asset-map:compile`, clears and
warms the prod cache, runs [`app:upgrade`](upgrading.md#the-upgrade-command)
(the upgrade lock, a dump into `var/backups` when migrations are pending, the
migrations in one transaction and the default views; a database still on the
global migration history is left alone, see [the module baselines](upgrading.md#the-module-baselines)),
switches `current` atomically, reloads
PHP-FPM, tells the workers to restart and keeps the last five releases. A
failed build is removed and the live release keeps running. Deploying the
commit that is already live does nothing (`FORCE=1` deploys it again), and only
one deploy runs at a time.

Settings, from the environment or `/srv/foresi/deploy.env`:

| Variable | Default |
| --- | --- |
| `DEPLOY_ROOT` | `/srv/foresi` |
| `REPO_URL` | `https://github.com/foresi/foresi.git` |
| `PHP`, `COMPOSER` | `php`, `composer` |
| `KEEP_RELEASES` | `5` |
| `SHARED_FILES`, `SHARED_DIRS` | `.env.local`; `var/share var/imports var/backups` |
| `RELOAD_FPM_COMMAND` | `sudo systemctl reload php8.4-fpm` (allow it in sudoers for the deploy user) |
| `PRE_MIGRATE_BACKUP` | `1`: `app:upgrade` dumps the database before pending migrations; `0` runs it with `--no-backup` |
| `BACKUP_COMMAND` | empty; a command run before pending migrations as well, such as `ops/backup.sh --tag pre-migrate` |
| `STOP_WORKERS` | `1` |

Migrations run before the switch, while the previous release still serves
requests, so a migration must not break the code of the previous release.
`messenger:stop-workers` is sent from the previous release too: the stop signal
is kept in a release's cache, and the workers read the cache of the release
they started from.

### Ploi

[`ops/ploi-deploy.sh.example`](../ops/ploi-deploy.sh.example) is the same
sequence as a Ploi deploy script for a site with zero-downtime deployment. Ploi
clones each release itself and switches the symlink only after the script, so
the script links `shared/` from the site's `-deploy` folder, builds, runs
`app:upgrade`, and leaves a background step that reloads PHP-FPM and restarts the daemon's
workers once the switch happened. Ploi keeps three releases.

## Rollback

```bash
sudo -u www-data /srv/foresi/current/ops/rollback.sh            # the release before the live one
sudo -u www-data /srv/foresi/current/ops/rollback.sh 20261105093000
```

It switches `current`, reloads PHP-FPM and restarts the workers. **It does not
revert database migrations.** The older code then runs against the newer schema,
which is fine when the migrations only added tables or nullable columns. When a
release notes a migration that is not backward compatible (its release notes say
so under "Upgrading"), roll back by restoring the dump taken just before it
([restore a pre-migrate dump](#restore-a-pre-migrate-dump)) together with the
code, and accept that whatever was written since is lost.

### Restore a pre-migrate dump

`app:upgrade` dumps the database into `shared/var/backups` before it migrates,
named after the newest migration before and after:
`pre-migrate-<from>-<to>.dump`. Stop the workers, switch to the release of
`<from>` with `ops/rollback.sh`, then load the dump into an empty database:

```bash
sudo -u postgres dropdb foresi && sudo -u postgres createdb -O foresi foresi
sudo -u postgres pg_restore --no-owner --role=foresi -d foresi /srv/foresi/shared/var/backups/pre-migrate-<from>-<to>.dump
```

With SQLite the dump is `pre-migrate-<from>-<to>.sqlite`, a copy of the
database: put it in the place of the database file. Start the workers and
check `/health`.

## Upgrades

The steps of an upgrade, the one stop to make when skipping versions, and the
upgrade notes of every release are in [upgrading](upgrading.md).

### The module baselines

Moved to [upgrading](upgrading.md#the-module-baselines).

### Modules that change their name

Moved to [upgrading](upgrading.md#modules-that-change-their-name).

### The address book as its own module

Moved to [upgrading](upgrading.md#the-address-book-as-its-own-module).

## Monitoring

- **`GET /health`** needs no sign-in and returns JSON with an overall `status`
  of `ok`, `degraded` or `down`, the version, and per check a status and a
  number: `database`, `worker` (seconds since its last beat; down after three
  minutes), `schedule` (seconds since the last tick; down after fifteen),
  `failed_messages`, `disk_free_percent` of the data disk and `system_mail`
  (degraded while `SYSTEM_MAILER_DSN` or `SYSTEM_MAIL_FROM` is unset). The HTTP status is
  `200` while ok or degraded and `503` when down. It is rate limited per client
  address (60 a minute) and holds no business data. The version is the release's, from the
  file `VERSION` that the release archive, the Docker image, the binary and `ops/deploy.sh`
  write (a deploy of a commit after a release reports `git describe`, such as
  `0.14.2-3-g26e3f59`); a checkout without it reports its branch and commit, such as
  `dev-main@26e3f59fe1a2`.
- Point an **uptime check** at `https://foresi.example.com/health` every five
  minutes, alerting on anything but `200`, and on `"status":"degraded"` if the
  monitor can match the body.
- **`bin/console app:health`** prints the same checks as a table and exits
  non-zero when down, for cron or a monitoring agent on the host.
- The status files of the backup and the restore check (see
  [scheduled jobs](#scheduled-jobs)).

## Backups

Two layers, both to an object store in another location than the server:

1. **Nightly logical backups with restic** ([`ops/backup.sh`](../ops/backup.sh)):
   a `pg_dump -Fc` of the database and the shared data directories
   (`shared/var/share`, `shared/var/imports`) in one encrypted, deduplicated
   snapshot, kept for **30 days daily and 120 months monthly (ten years)**, the
   accounting retention period. The directories are backed up as they are, not
   as a tar, so unchanged files cost nothing the next night and a single file
   can be restored.
2. **Continuous WAL archiving with pgBackRest** for point-in-time recovery
   within the last weeks, to the same object store.

The database and the files belong together: a sent document, a raw bank e-mail,
a logo or an attachment of a record (`attachments/<id>`) is referred to
by a row and checked against its SHA-256. Back both up and restore them as a pair.

**Erased personal data.** Backups are never rewritten: an erasure of a person's
data stays in the snapshots taken before it until they expire. Each erasure is
also written, by ids only, to the erasure ledger
`shared/var/share/<env>/privacy/erasures.jsonl`, which the snapshot carries with
the share directory. After a restore, `app:upgrade` applies again every erasure
of the ledger that the restored database lacks
([ADR 0064](adr/0064-erasures-outlive-a-restore.md)): run it before the
application takes requests, as `ops/restore.sh` does. Keep the live ledger: it
holds the erasures since the snapshot. A line that cannot be written is logged
as critical; append it by hand from the log or confirm that erasure again.

### Setting up restic

The scripts read their settings from `/etc/foresi/backup.env` (another file
with `BACKUP_ENV_FILE`); a value in that file wins over the same variable in the
environment. Create it owned by root, group `www-data`, mode `0640`:

```bash
RESTIC_REPOSITORY=s3:https://s3.example.com/foresi-backups
RESTIC_PASSWORD_FILE=/etc/foresi/restic-password
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
PGHOST=127.0.0.1
PGUSER=foresi_backup
PGDATABASE=foresi
PGPASSFILE=/etc/foresi/pgpass
SHARED_DATA_DIRS="/srv/foresi/shared/var/share /srv/foresi/shared/var/imports"
SHARE_DIR=/srv/foresi/shared/var/share
```

Generate the repository password once (`openssl rand -base64 32 >
/etc/foresi/restic-password`, mode `0640`) and **keep a copy outside the
server** (a password manager): without it the backups cannot be read. The first
run initialises the repository. Give the backup a role of its own that can read
everything and create the scratch database of the restore check:

```sql
CREATE ROLE foresi_backup LOGIN PASSWORD '...' CREATEDB IN ROLE pg_read_all_data;
```

Run the backup as the application user, which can read the data directories.
`ops/backup.sh` takes `--tag NAME` (default `daily`) and `--prune` (or
`PRUNE=1`), which also frees the space of forgotten snapshots; prune weekly. The
dump exists on the server's disk only while it is being uploaded. Also keep a
copy of `shared/.env.local` (above all `APP_SECRET`, `MAIL_SECRET_KEYS` and
`WEBHOOK_SECRET_KEYS`) in a password manager; it is deliberately not part of the snapshot.

### WAL archiving with pgBackRest

[pgBackRest](https://pgbackrest.org/user-guide.html) archives every WAL segment
as PostgreSQL writes it and takes base backups, so the database can be restored
to any moment. A minimal `/etc/pgbackrest/pgbackrest.conf`:

```ini
[global]
repo1-type=s3
repo1-s3-endpoint=s3.example.com
repo1-s3-bucket=foresi-wal
repo1-s3-region=eu-central-1
repo1-path=/pgbackrest
repo1-retention-full=4
repo1-cipher-type=aes-256-cbc
compress-type=zst
start-fast=y

[foresi]
pg1-path=/var/lib/postgresql/17/main
```

Put the S3 keys and `repo1-cipher-pass` in a file only `postgres` reads (for
example `/etc/pgbackrest/conf.d/secrets.conf`). In `postgresql.conf`:

```
archive_mode = on
archive_command = 'pgbackrest --stanza=foresi archive-push %p'
wal_level = replica
```

**Changing `archive_mode` takes effect only after a restart of PostgreSQL**
(not a reload): plan a short outage. Then, as `postgres`:

```bash
pgbackrest --stanza=foresi stanza-create
pgbackrest --stanza=foresi check
pgbackrest --stanza=foresi --type=full backup     # weekly, and --type=diff daily
```

With `repo1-retention-full=4` and a weekly full backup the point-in-time window
is about four weeks; the restic snapshots cover the ten years.

## Restore check

[`ops/restore-check.sh`](../ops/restore-check.sh) proves the backups can be
read. It restores the newest snapshot into a temporary directory and a scratch
database `foresi_restore_check_<time>`, checks that the snapshot is at most 26
hours old (`MAX_AGE_HOURS`), compares the row counts of `invoice`, `payment`,
`party` and `recurring_invoice` with the live database (they may differ by
`TOLERANCE_ROWS`, 50, plus `TOLERANCE_PERCENT`, 5 %, the rows written since the
backup), checks the SHA-256 of a random sample of 20 sent documents
(`SAMPLE_DOCUMENTS`) against `invoice_send.pdf_sha256`, and checks that every
erasure in the restored database is in the restored erasure ledger. It drops the scratch
database and the temporary directory, writes its status file and exits non-zero
on any problem. It reads the same `/etc/foresi/backup.env`; run it weekly, and
after any change to the backup.

## Restore

[`ops/restore.sh`](../ops/restore.sh) restores the database and the data
directories from a snapshot. Run it by hand, as root, after reading the plan at
the top of the script:

```bash
sudo /srv/foresi/current/ops/restore.sh --snapshot latest           # shows the snapshot, changes nothing
sudo /srv/foresi/current/ops/restore.sh --snapshot 1a2b3c4d --yes
sudo /srv/foresi/current/ops/restore.sh --before "2026-11-06 10:00" --yes
```

It stops PHP-FPM and the workers (`STOP_COMMAND`), restores the dump into a new
database and swaps it for the live one, moves the live data directories aside
(`<dir>.before-<time>`), puts the restored ones in place, adds the lines of the
live erasure ledger to the restored one (`LEDGER`), runs `app:upgrade`
(`UPGRADE_COMMAND`), which applies again the erasures the restored database
lacks, and starts everything again (`START_COMMAND`). When `app:upgrade` fails,
the application stays stopped: fix it, run it again, then start. Nothing is deleted: remove the old database
(`foresi_before_<time>`) and directories once the restore is confirmed. The
database role needs to create and rename databases: set `RESTORE_PGUSER=postgres`
(with its password in `PGPASSFILE`); the backup's own role cannot.
`restic snapshots --tag foresi` lists the snapshots.

**To a point in time** between two snapshots, restore the database with
pgBackRest and the files from the newest snapshot before that time:

```bash
sudo systemctl stop 'foresi-worker@*' php8.4-fpm
sudo systemctl stop postgresql
sudo -u postgres pgbackrest --stanza=foresi --delta --type=time \
    --target="2026-11-06 10:00:00+01" --target-action=promote restore
sudo systemctl start postgresql
sudo /srv/foresi/current/ops/restore.sh --before "2026-11-06 10:00" --files-only --yes
```

The script runs `app:upgrade` with the files in place, which applies the
erasures since that time again.

Files written after that snapshot (documents sent, bank mail received) are then
missing for rows that the database still has; the restore check and the pages
of those documents report them. Restore the code of the release that ran at that
time too, if the schema has changed since ([rollback](#rollback)).

## Go-live checklist

- [ ] PHP 8.4 with every extension of the [requirements](#requirements); `composer check-platform-reqs --no-dev` passes in the release.
- [ ] PostgreSQL 17; `DATABASE_URL` uses a role that owns only the Foresi database.
- [ ] `APP_SECRET`, `MAIL_SECRET_KEYS`, `WEBHOOK_SECRET_KEYS` and `.env.local` stored in a password manager, outside the server.
- [ ] `DEFAULT_URI` is the public https address; HTTP redirects to HTTPS; an answer over HTTPS carries `Strict-Transport-Security` (behind a proxy: `SYMFONY_TRUSTED_PROXIES` is set).
- [ ] Upload limits of 50M in PHP and the web server; timeouts of ten minutes for the accountant pack.
- [ ] `SYMFONY_TRUSTED_PROXIES` set when a proxy is in front.
- [ ] `MCP_ALLOWED_HOSTS` holds the public host (such as `app.example.com`) if assistants connect to `/mcp`.
- [ ] The worker runs under a supervisor and restarts after a reboot; `/health` shows the worker and the schedule `ok`.
- [ ] Cron or timers run the backup and the restore check; failure mail reaches you.
- [ ] One backup has run and the restore check passed; the restic password and the pgBackRest cipher pass are kept outside the server.
- [ ] WAL archiving runs (`pgbackrest --stanza=foresi check`).
- [ ] An uptime check calls `/health` every five minutes.
- [ ] Every user has enrolled two-factor sign-in (`APP_REQUIRE_2FA=true`).
- [ ] A deploy and a rollback have been tried once, outside working hours.
- [ ] Moving from iDoklad: the [checklist for the switch day](recurring.md#checklist-for-the-switch-day) of the recurring invoices, and the bank mail [checks](bank-pairing.md#checking-the-setup).

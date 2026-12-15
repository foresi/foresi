# Foresi skeleton

The starting point of a [Foresi](https://foresi.app) application: an open-source business system for small firms. It installs the core and the screens; you add the modules you need.

Foresi is developed in [foresi/foresi](https://github.com/foresi/foresi), and the skeleton is written from it (`packages/skeleton` and `bin/skeleton` there). Report issues and send changes there.

## Requirements

- PHP 8.4 with the ctype, dom, gd, iconv, intl, sodium and zip extensions, and pdo_pgsql
- PostgreSQL 17
- Composer 2

Or only Docker, to build and run the application's image (see [Image](#image)).

## Create an application

```bash
composer create-project foresi/skeleton my-foresi
cd my-foresi
```

Commit `composer.lock`: a deploy and the image install exactly what it lists.

## Add modules

A module is a Composer package. Installed means enabled: its screens, API, migrations and settings come with it, and nothing is listed by hand.

```bash
composer require foresi/work foresi/invoicing
```

The published modules are [listed on Packagist](https://packagist.org/packages/foresi/). Removing one with `composer remove` removes its screens and routes; its tables stay until you drop them.

A module of your own, or of another vendor, is built on Foresi's module API, which the [module author guide](https://github.com/foresi/foresi/blob/main/docs/modules.md) teaches step by step. Keep your own module in `modules/` as a path repository:

```bash
composer config repositories.fleet path modules/fleet
composer require acme/fleet:@dev
php bin/console app:modules:check
```

Your own code that is not a module goes in `src/` (namespace `App\`). A file in `config/packages/` overrides the configuration the packages bring, for example `config/packages/mailer.yaml`.

## Image

`Dockerfile`, `docker/` and `.dockerignore` are Foresi's own, the files the official image `ghcr.io/foresi/foresi` is built from. Built here, the image has this application's modules and no others:

```bash
docker build -t my-foresi --build-arg FORESI_VERSION="$(jq -r '.packages[] | select(.name == "foresi/shared") | .version' composer.lock)" .
```

`.github/workflows/image.yml` builds it on every pull request and publishes it to this repository's packages on GitHub from `main` and from every tag `vX.Y.Z`. `compose.yaml` runs it with PostgreSQL: set `FORESI_IMAGE` to your image. Installing, settings, upgrades and backups are those of the official image: see [Docker](https://github.com/foresi/foresi/blob/main/docs/docker.md).

## On a server

Put the settings of the installation in `.env.local` (never commit it); `.env` lists every setting with its default. `ops/deploy.sh` builds a release on the server and runs `bin/console app:upgrade`, which migrates the database with a lock, a dump first and no downgrade. `ops/` also holds the backup, restore and rollback scripts, with systemd units and a Ploi deploy script; the [operations guide](https://github.com/foresi/foresi/blob/main/docs/operations.md) describes them. `ops/deploy.sh` reads `REPO_URL`, the git URL of your application, from `deploy.env`.

## Updates

Versions follow Foresi's releases. Under 0.x, the `^0.Y` of `foresi/core` and `foresi/ui` in `composer.json` stays within that minor version; raise it to move to the next one.

```bash
composer update 'foresi/*'
```

Read the [upgrade notes](https://github.com/foresi/foresi/blob/main/docs/upgrading.md) of the versions in between, then deploy or build the image again; `app:upgrade` migrates the database when the new release starts.

## Licence

AGPL-3.0-only. See [LICENSE](LICENSE).

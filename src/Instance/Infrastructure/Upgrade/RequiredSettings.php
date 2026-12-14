<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Instance\Infrastructure\Upgrade;

/**
 * The environment variables an installation must set itself. Every other
 * variable the application reads has a default in the container (an
 * `env(NAME)` parameter), so a server whose environment predates a new
 * setting keeps working; a test holds every variable to one or the other.
 * These have none because no default is safe: a secret, the database, the
 * public address. docs/reference/environment.md lists them as required.
 */
final class RequiredSettings
{
    /**
     * Required wherever the application runs.
     */
    public const array ALWAYS = ['APP_SECRET', 'DATABASE_URL', 'DEFAULT_URI', 'MAIL_SECRET_KEYS'];

    /**
     * Required where a module that reads them is installed.
     */
    public const array OF_MODULES = ['WEBHOOK_SECRET_KEYS'];

    /**
     * The variables of ALWAYS that the environment lacks. An empty value counts
     * as set: some of them document what empty means.
     *
     * @param array<mixed> $environment the process environment with what the .env files added
     *
     * @return list<string>
     */
    public static function missing(array $environment): array
    {
        return array_values(array_filter(
            self::ALWAYS,
            static fn (string $name): bool => !\array_key_exists($name, $environment),
        ));
    }
}

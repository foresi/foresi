<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Security;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The client that asks the list of breached passwords: 5 seconds without an
 * answer, and 5 seconds in all, as the public registers have. The check runs
 * while a person signs in or changes a password, so a list that hangs must not
 * hold the page until PHP's socket timeout. A timeout is an error of the
 * client, which BreachedPasswords answers as Unavailable.
 */
final class BreachListClient
{
    public const float TIMEOUT_SECONDS = 5.0;

    public static function create(HttpClientInterface $http): HttpClientInterface
    {
        return $http->withOptions([
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::TIMEOUT_SECONDS,
        ]);
    }
}

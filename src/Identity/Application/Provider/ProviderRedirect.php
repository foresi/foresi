<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

/**
 * Where to send the person, and the attempt to keep in their session until they come back.
 */
final readonly class ProviderRedirect
{
    public function __construct(public string $url, public AuthorizationAttempt $attempt)
    {
    }
}

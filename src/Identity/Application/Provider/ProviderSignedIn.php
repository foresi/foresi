<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\User;

/**
 * The person a provider signed in, and whether that counts as a second factor
 * too: only when the owner trusts the provider's multi-factor sign-in and the
 * ID token says the person used it (amr).
 */
final readonly class ProviderSignedIn
{
    public function __construct(public User $user, public bool $multiFactor)
    {
    }
}

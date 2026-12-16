<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\User;

/**
 * Tells a person by e-mail that an account at a provider was linked to theirs or unlinked
 * (OWASP Authentication Cheat Sheet), so a change they did not make does not go unseen.
 */
interface ExternalIdentityNotice
{
    public function send(User $user, ExternalIdentityChange $change, string $providerName, ?string $account, \DateTimeImmutable $at): void;
}

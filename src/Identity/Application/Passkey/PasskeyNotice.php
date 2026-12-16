<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

use Foresi\Identity\Domain\User;

/**
 * Tells the person a passkey was added to or removed from their account, so a
 * change they did not make does not go unnoticed (OWASP MFA Cheat Sheet: notify
 * out of band when a factor changes).
 */
interface PasskeyNotice
{
    public function send(User $user, PasskeyChange $change, string $passkeyName, \DateTimeImmutable $at): void;
}

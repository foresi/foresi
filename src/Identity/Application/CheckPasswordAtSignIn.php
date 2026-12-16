<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Psr\Clock\ClockInterface;

/**
 * After a successful sign-in with a password, checks that password against the
 * known breaches once every User::PASSWORD_CHECK_INTERVAL. A breached password
 * must be changed before the person goes on (NIST SP 800-63B rev 4 §3.1.1.2:
 * force a change on evidence of compromise). It stays unchecked until it is
 * changed, so every sign-in asks again; an unreachable list leaves it unchecked
 * too and lets the person in (fail open), so it is tried at the next sign-in.
 */
final readonly class CheckPasswordAtSignIn
{
    public function __construct(
        private UserRepository $users,
        private CompromisedPasswords $compromised,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool whether the person must change the password before going on
     */
    public function mustChange(string $userId, #[\SensitiveParameter] string $password): bool
    {
        $user = $this->users->findById($userId);
        $now = $this->clock->now();
        if (!$user instanceof \Foresi\Identity\Domain\User || !$user->passwordCheckDue($now)) {
            return false;
        }
        $check = $this->compromised->check($password);
        if (BreachCheck::Clear === $check) {
            $user->markPasswordChecked($now);
            $this->users->save($user);
        }

        return BreachCheck::Breached === $check;
    }
}

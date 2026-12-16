<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Identity\Domain\User;
use Psr\Clock\ClockInterface;

/**
 * A person sets a new password for their own account. The current password is
 * the proof that it is them, so no separate confirmation is asked. The new
 * password follows the PasswordPolicy.
 *
 * A password found in a known breach at sign-in is replaced without asking for
 * it again: the person gave it a moment ago to sign in (replaceBreached).
 *
 * A person without a password, who joined through a sign-in provider, sets a
 * first one (setFirst). There is no current password to ask, so the caller has
 * them confirm it is them first: with their code, or by signing in again at the
 * provider (ADR 0060).
 */
final readonly class ChangePassword
{
    public function __construct(
        private UserRepository $users,
        private PasswordHashing $hashing,
        private PasswordPolicy $policy,
        private PasswordChangedNotice $notice,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PasswordRefused
     */
    public function change(string $userId, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPassword): User
    {
        $user = $this->users->findById($userId) ?? throw PasswordRefused::unknownUser();
        $hash = $user->passwordHash() ?? throw PasswordRefused::noPassword();
        if (!$this->hashing->verify($hash, $currentPassword)) {
            throw PasswordRefused::currentWrong();
        }
        $this->set($user, $newPassword);

        return $user;
    }

    /**
     * The person signed in with a password found in a known breach and must
     * choose another before going on. The breached one is refused even while
     * the list cannot be asked.
     *
     * @throws PasswordRefused
     */
    public function replaceBreached(string $userId, #[\SensitiveParameter] string $newPassword): User
    {
        $user = $this->users->findById($userId) ?? throw PasswordRefused::unknownUser();
        if ($this->hashing->verify($user->passwordHash() ?? '', $newPassword)) {
            throw PasswordRefused::newPassword(PasswordRefused::COMPROMISED, 'The password is known from a data breach.');
        }
        $this->set($user, $newPassword);

        return $user;
    }

    /**
     * The first password of a person who has none. The caller has had them confirm it is them.
     *
     * @throws PasswordRefused
     */
    public function setFirst(string $userId, #[\SensitiveParameter] string $newPassword): User
    {
        $user = $this->users->findById($userId) ?? throw PasswordRefused::unknownUser();
        if ($user->hasPassword()) {
            throw PasswordRefused::hasPassword();
        }
        $this->set($user, $newPassword);

        return $user;
    }

    /**
     * @throws PasswordRefused
     */
    private function set(User $user, #[\SensitiveParameter] string $newPassword): void
    {
        $this->policy->check($newPassword);
        $user->changePassword($this->hashing->hash($newPassword));
        $this->users->save($user);
        $this->notice->send($user, $this->clock->now());
    }
}

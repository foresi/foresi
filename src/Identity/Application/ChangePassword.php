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
        if (!$this->hashing->verify($user->passwordHash(), $currentPassword)) {
            throw PasswordRefused::currentWrong();
        }
        $this->policy->check($newPassword);
        $user->changePassword($this->hashing->hash($newPassword));
        $this->users->save($user);
        $this->notice->send($user, $this->clock->now());

        return $user;
    }
}

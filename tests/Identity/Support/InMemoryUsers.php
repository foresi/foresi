<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;

final class InMemoryUsers implements UserRepository
{
    /** @var array<string, User> by id */
    public array $users = [];
    public int $saves = 0;

    public function __construct(User ...$users)
    {
        foreach ($users as $user) {
            $this->users[$user->id()] = $user;
        }
    }

    public function findByEmail(string $email): ?User
    {
        foreach ($this->users as $user) {
            if ($user->email() === $email) {
                return $user;
            }
        }

        return null;
    }

    public function findById(string $id): ?User
    {
        return $this->users[$id] ?? null;
    }

    public function findByPendingEmailToken(string $tokenHash): ?User
    {
        return null;
    }

    public function findByPasswordResetToken(string $tokenHash): ?User
    {
        $hashOf = \Closure::bind(static fn (User $user): ?string => $user->passwordResetTokenHash, null, User::class);

        return array_find($this->users, static fn (User $user): bool => $hashOf($user) === $tokenHash);
    }

    public function namesOf(array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            if (isset($this->users[$id])) {
                $names[$id] = $this->users[$id]->displayName();
            }
        }

        return $names;
    }

    public function save(User $user): void
    {
        $this->users[$user->id()] = $user;
        ++$this->saves;
    }
}

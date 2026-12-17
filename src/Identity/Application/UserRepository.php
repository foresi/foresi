<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Identity\Domain\User;

interface UserRepository
{
    public function findByEmail(string $email): ?User;

    public function findById(string $id): ?User;

    /**
     * The person whose e-mail change waits for the link with this SHA-256.
     */
    public function findByPendingEmailToken(string $tokenHash): ?User;

    /**
     * The person whose password reset waits for the link with this SHA-256.
     */
    public function findByPasswordResetToken(string $tokenHash): ?User;

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> display name by id; an id without a user is left out
     */
    public function namesOf(array $ids): array;

    public function save(User $user): void;
}

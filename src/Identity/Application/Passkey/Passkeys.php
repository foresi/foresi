<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

use Foresi\Identity\Domain\Passkey;

/**
 * The passkeys of the people of the instance.
 */
interface Passkeys
{
    /**
     * @return list<Passkey> the person's passkeys, the oldest first
     */
    public function of(string $userId): array;

    public function count(string $userId): int;

    public function byCredentialId(string $credentialId): ?Passkey;

    public function save(Passkey $passkey): void;

    public function remove(Passkey $passkey): void;
}

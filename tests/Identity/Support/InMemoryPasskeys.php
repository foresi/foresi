<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Identity\Application\Passkey\Passkeys;
use Foresi\Identity\Domain\Passkey;

final class InMemoryPasskeys implements Passkeys
{
    /** @var array<string, Passkey> by id */
    public array $passkeys = [];

    public function of(string $userId): array
    {
        return array_values(array_filter($this->passkeys, static fn (Passkey $passkey): bool => $passkey->userId() === $userId));
    }

    public function count(string $userId): int
    {
        return \count($this->of($userId));
    }

    public function byCredentialId(string $credentialId): ?Passkey
    {
        foreach ($this->passkeys as $passkey) {
            if ($passkey->credentialId() === $credentialId) {
                return $passkey;
            }
        }

        return null;
    }

    public function save(Passkey $passkey): void
    {
        $this->passkeys[$passkey->id()] = $passkey;
    }

    public function remove(Passkey $passkey): void
    {
        unset($this->passkeys[$passkey->id()]);
    }
}

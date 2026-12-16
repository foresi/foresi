<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Identity\Application\Provider\ExternalIdentities;
use Foresi\Identity\Domain\ExternalIdentity;

final class InMemoryExternalIdentities implements ExternalIdentities
{
    /** @var array<string, ExternalIdentity> */
    private array $identities = [];

    /** @var list<string> the ids of the identities saved, in order */
    public array $saved = [];

    public function of(string $userId): array
    {
        return array_values(array_filter($this->identities, static fn (ExternalIdentity $identity): bool => $identity->userId() === $userId));
    }

    public function bySubject(string $issuer, string $subject): ?ExternalIdentity
    {
        foreach ($this->identities as $identity) {
            if ($identity->issuer() === $issuer && $identity->subject() === $subject) {
                return $identity;
            }
        }

        return null;
    }

    public function ofProvider(string $providerId): array
    {
        return array_values(array_filter($this->identities, static fn (ExternalIdentity $identity): bool => $identity->providerId() === $providerId));
    }

    public function removeOfProvider(string $providerId): void
    {
        $this->identities = array_filter($this->identities, static fn (ExternalIdentity $identity): bool => $identity->providerId() !== $providerId);
    }

    public function save(ExternalIdentity $identity): void
    {
        $this->identities[$identity->id()] = $identity;
        $this->saved[] = $identity->id();
    }

    public function remove(ExternalIdentity $identity): void
    {
        unset($this->identities[$identity->id()]);
    }

    public function count(): int
    {
        return \count($this->identities);
    }
}

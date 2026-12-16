<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\ExternalIdentity;

/**
 * The accounts at sign-in providers that people linked to theirs (ADR 0060).
 */
interface ExternalIdentities
{
    /**
     * @return list<ExternalIdentity> in the order they were linked
     */
    public function of(string $userId): array;

    public function bySubject(string $issuer, string $subject): ?ExternalIdentity;

    /**
     * @return list<ExternalIdentity> every link made through the provider
     */
    public function ofProvider(string $providerId): array;

    /**
     * Removes every link made through the provider.
     */
    public function removeOfProvider(string $providerId): void;

    public function save(ExternalIdentity $identity): void;

    public function remove(ExternalIdentity $identity): void;
}

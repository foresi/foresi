<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

/**
 * A new credential whose attestation was verified: what Foresi keeps of it.
 */
final readonly class RegisteredCredential
{
    /**
     * @param list<string> $transports
     */
    public function __construct(
        public string $credentialId,
        public string $publicKey,
        public int $signCount,
        public array $transports,
        public string $aaguid,
        public bool $backupEligible,
        public bool $backupState,
    ) {
    }
}

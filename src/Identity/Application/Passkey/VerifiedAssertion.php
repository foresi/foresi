<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

/**
 * A sign-in answer whose signature, challenge, origin and user verification
 * were checked against the stored passkey.
 */
final readonly class VerifiedAssertion
{
    public function __construct(
        public int $signCount,
        public bool $backupState,
    ) {
    }
}

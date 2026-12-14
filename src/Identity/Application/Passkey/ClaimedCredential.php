<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

/**
 * Which passkey a sign-in answer says it comes from, and for whom, before it
 * is verified: only to find the stored key that verifies it.
 */
final readonly class ClaimedCredential
{
    public function __construct(
        public string $credentialId,
        /** The person's handle, base64url; null when the authenticator sent none. */
        public ?string $userHandle,
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

/**
 * One WebAuthn ceremony begun: the options the browser gets, and the state the
 * server keeps in the session until the answer comes (the challenge among it).
 * The state never leaves the server.
 */
final readonly class PasskeyChallenge
{
    public function __construct(
        /** The JSON of PublicKeyCredentialCreationOptions or PublicKeyCredentialRequestOptions. */
        public string $options,
        public string $state,
    ) {
    }
}

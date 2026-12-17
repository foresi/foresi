<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\SignInProviderKind;

/**
 * What an owner fills in for a sign-in provider. The issuer is the provider's
 * address for any provider and the directory (tenant) for Microsoft; Google
 * needs neither. A blank secret on a change keeps the one saved. Trusting the
 * provider's multi-factor sign-in is off unless the owner turns it on.
 */
final readonly class SignInProviderInput
{
    public function __construct(
        public SignInProviderKind $kind,
        public string $name,
        public string $issuer,
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
        public bool $enabled = true,
        public bool $trustsProviderMfa = false,
    ) {
    }
}

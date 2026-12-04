<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\OAuth;

/**
 * Checks the signature of a client assertion (RFC 7523) with a key of the
 * client's JWK Set, and that it is current. What its claims say is checked by
 * ClientAssertions.
 */
interface ClientAssertionSignatures
{
    /**
     * @param array<string, mixed> $keySet    a JWK Set (RFC 7517, 5)
     * @param string|null          $algorithm the one algorithm the client signs with, when it named one
     *
     * @return array<string, mixed> the claims
     *
     * @throws UnknownSigningKey when no key of the set is the one that signed it
     * @throws OAuthRefused      when it is not a JWT signed with an allowed algorithm, or its signature, exp or nbf fails
     */
    public function verify(string $assertion, array $keySet, ?string $algorithm, \DateTimeImmutable $now): array;
}

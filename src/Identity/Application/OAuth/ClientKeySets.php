<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\OAuth;

/**
 * Reads the JWK Set a private_key_jwt client publishes at its jwks_uri (RFC
 * 7517, 5) with the care of a metadata document: https on a public address
 * only, no redirects, a short time and a small size.
 */
interface ClientKeySets
{
    /**
     * @return array<string, mixed> the decoded JSON object
     *
     * @throws OAuthRefused when the key set cannot be read or is not a JSON object
     */
    public function fetchKeySet(string $url): array;
}

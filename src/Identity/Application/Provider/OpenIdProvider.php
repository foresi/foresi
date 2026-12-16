<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\SignInProvider;

/**
 * Foresi as an OpenID Connect client of a sign-in provider (ADR 0060): the
 * provider's configuration, where to send the person, and who they are when the
 * provider sends them back.
 */
interface OpenIdProvider
{
    /**
     * The issuer the provider's configuration at the URL names (OpenID Connect Discovery 1.0).
     *
     * @throws ProviderRefused UNREACHABLE when the configuration cannot be read
     */
    public function issuerAt(string $discoveryUrl): string;

    /**
     * Where to send the person: the provider's authorization endpoint with the code flow,
     * the state, the nonce and the PKCE challenge of the attempt.
     *
     * @throws ProviderRefused UNREACHABLE when the configuration cannot be read
     */
    public function authorizationUrl(SignInProvider $provider, AuthorizationAttempt $attempt, string $redirectUri): string;

    /**
     * Exchanges the code of the provider's answer and checks the ID token it returns.
     *
     * @param array<string, string> $response the parameters the provider sent the person back with
     *
     * @throws ProviderRefused FAILED when the answer does not sign anyone in
     */
    public function identity(SignInProvider $provider, #[\SensitiveParameter] string $clientSecret, AuthorizationAttempt $attempt, string $redirectUri, array $response): ProviderIdentity;
}

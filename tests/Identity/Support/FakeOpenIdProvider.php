<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use Foresi\Identity\Application\Provider\OpenIdProvider;
use Foresi\Identity\Application\Provider\ProviderIdentity;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Domain\SignInProvider;

/**
 * A provider that names the issuer it was told to and vouches for the identity it was told to,
 * recording what Foresi asked of it.
 */
final class FakeOpenIdProvider implements OpenIdProvider
{
    /** @var array<string, string> the issuer each discovery URL names; one not here cannot be reached */
    public array $issuers = [];
    public ?ProviderIdentity $identity = null;
    /** @var list<array{secret: string, redirect: string, response: array<string, string>, attempt: AuthorizationAttempt}> */
    public array $exchanges = [];

    public function issuerAt(string $discoveryUrl): string
    {
        return $this->issuers[$discoveryUrl] ?? throw ProviderRefused::unreachable('it could not be reached');
    }

    public function authorizationUrl(SignInProvider $provider, AuthorizationAttempt $attempt, string $redirectUri): string
    {
        return $provider->issuer().'/authorize?'.http_build_query(['client_id' => $provider->clientId(), 'redirect_uri' => $redirectUri, 'state' => $attempt->state, 'nonce' => $attempt->nonce, 'code_challenge' => $attempt->codeChallenge()]);
    }

    public function identity(SignInProvider $provider, #[\SensitiveParameter] string $clientSecret, AuthorizationAttempt $attempt, string $redirectUri, array $response): ProviderIdentity
    {
        $this->exchanges[] = ['secret' => $clientSecret, 'redirect' => $redirectUri, 'response' => $response, 'attempt' => $attempt];

        return $this->identity ?? throw ProviderRefused::failed('The ID token did not verify.');
    }
}

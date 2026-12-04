<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\OAuth;

use Foresi\Identity\Domain\OAuth\ClientAuthMethod;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\OAuthClientKind;
use Foresi\Identity\Domain\OAuth\RedirectUri;
use Psr\Clock\ClockInterface;

/**
 * Who an OAuth client is (ADR 0036). A client id that is an https URL is a
 * client ID metadata document: it is read, checked and kept for a day. Such a
 * client is public (token_endpoint_auth_method "none") or signs a JWT with a
 * key it publishes ("private_key_jwt"). Any other client id must have been
 * registered (RFC 7591), which only public clients can: no secret is ever issued.
 */
final readonly class OAuthClients
{
    /** How long a metadata document is trusted before it is read again. */
    public const int METADATA_TTL_SECONDS = 86400;
    public const string REGISTERED_PREFIX = 'foresi_client_';

    public function __construct(
        private OAuthStore $store,
        private ClientMetadataDocuments $documents,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OAuthRefused
     */
    public function resolve(string $clientId): OAuthClient
    {
        if ('' === $clientId || \strlen($clientId) > OAuthClient::CLIENT_ID_MAX_LENGTH) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'The client_id is missing.');
        }
        $known = $this->store->clientByClientId($clientId);
        if (!str_starts_with($clientId, 'https://')) {
            return $known ?? throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'The client is not registered.');
        }

        $now = $this->clock->now();
        if ($known instanceof OAuthClient && $known->describedAt() > $now->modify(\sprintf('-%d seconds', self::METADATA_TTL_SECONDS))) {
            return $known;
        }
        [$name, $redirectUris, [$method, $algorithm, $jwksUri, $jwks]] = $this->readDocument($clientId);
        if ($known instanceof OAuthClient) {
            $known->describe($name, $redirectUris, $now);
            $known->authenticateWith($method, $algorithm, $jwksUri, $jwks, $now);
            $this->store->flush();

            return $known;
        }
        $client = new OAuthClient($clientId, OAuthClientKind::Metadata, $name, $redirectUris, $now);
        $client->authenticateWith($method, $algorithm, $jwksUri, $jwks, $now);
        $this->store->addClient($client);
        $this->store->flush();

        return $client;
    }

    /**
     * A known client without fetching anything: for the token endpoint, which
     * only ever sees clients that went through the consent screen.
     *
     * @throws OAuthRefused
     */
    public function known(string $clientId): OAuthClient
    {
        return ('' === $clientId ? null : $this->store->clientByClientId($clientId))
            ?? throw new OAuthRefused(OAuthRefused::INVALID_CLIENT, 'The client is not known.');
    }

    /**
     * Dynamic client registration (RFC 7591) of a public client.
     *
     * @param array<mixed> $metadata
     *
     * @throws OAuthRefused
     */
    public function register(array $metadata): OAuthClient
    {
        $redirectUris = $this->redirectUris($metadata, OAuthRefused::INVALID_REDIRECT_URI);
        $method = $metadata['token_endpoint_auth_method'] ?? 'none';
        if ('none' !== $method) {
            throw new OAuthRefused(OAuthRefused::INVALID_CLIENT_METADATA, 'Only public clients are registered: token_endpoint_auth_method must be "none".');
        }
        foreach (['grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']] as $field => $allowed) {
            $values = $metadata[$field] ?? $allowed;
            if (!\is_array($values) || array_any($values, static fn (mixed $value): bool => !\in_array($value, $allowed, true))) {
                throw new OAuthRefused(OAuthRefused::INVALID_CLIENT_METADATA, \sprintf('Only %s are supported as %s.', implode(' and ', $allowed), $field));
            }
        }
        $name = $metadata['client_name'] ?? null;
        $name = \is_string($name) && '' !== trim($name) ? $name : RedirectUri::displayHost($redirectUris[0]);

        $client = new OAuthClient(self::REGISTERED_PREFIX.bin2hex(random_bytes(16)), OAuthClientKind::Registered, $name, $redirectUris, $this->clock->now());
        $this->store->addClient($client);
        $this->store->flush();

        return $client;
    }

    /**
     * @return array{string, list<string>, array{ClientAuthMethod, ?string, ?string, ?array<string, mixed>}} the name, the redirect URIs and how it authenticates
     *
     * @throws OAuthRefused
     */
    private function readDocument(string $url): array
    {
        if (!self::isMetadataUrl($url)) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'The client_id is not a valid client ID metadata document URL.');
        }
        $document = $this->documents->fetch($url);
        if (($document['client_id'] ?? null) !== $url) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'The client ID metadata document names another client_id.');
        }
        $authentication = $this->authentication($document);
        $redirectUris = $this->redirectUris($document, OAuthRefused::INVALID_CLIENT);
        $name = $document['client_name'] ?? null;

        return [\is_string($name) && '' !== trim($name) ? $name : RedirectUri::displayHost($url), $redirectUris, $authentication];
    }

    /**
     * How the client of a metadata document proves itself at the token endpoint:
     * as its token_endpoint_auth_method says, "none" when it says nothing. A
     * private_key_jwt client publishes its keys at a jwks_uri or in jwks, and may
     * name the one algorithm it signs with. A secret is never accepted.
     *
     * @param array<string, mixed> $document
     *
     * @return array{ClientAuthMethod, ?string, ?string, ?array<string, mixed>} the method, the algorithm, the jwks_uri and the jwks
     *
     * @throws OAuthRefused
     */
    private function authentication(array $document): array
    {
        $method = $document['token_endpoint_auth_method'] ?? ClientAuthMethod::None->value;
        $method = \is_string($method) ? ClientAuthMethod::tryFrom($method) : null;
        if (isset($document['client_secret']) || !$method instanceof ClientAuthMethod) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'Only clients without a secret are supported: token_endpoint_auth_method must be "none" or "private_key_jwt".');
        }
        if (ClientAuthMethod::None === $method) {
            return [$method, null, null, null];
        }
        $algorithm = $document['token_endpoint_auth_signing_alg'] ?? null;
        if (null !== $algorithm && !\in_array($algorithm, ClientAssertions::ALGORITHMS, true)) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'token_endpoint_auth_signing_alg must be one of '.implode(', ', ClientAssertions::ALGORITHMS).'.');
        }
        $uri = $document['jwks_uri'] ?? null;
        $jwks = $document['jwks'] ?? null;
        $algorithm = \is_string($algorithm) ? $algorithm : null;
        if ((null === $uri) === (null === $jwks)) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'A private_key_jwt client publishes its keys at a jwks_uri or in jwks, one of the two.');
        }
        if (null !== $uri && (!\is_string($uri) || \strlen($uri) > OAuthClient::CLIENT_ID_MAX_LENGTH || !self::isMetadataUrl($uri))) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'The jwks_uri must be an https URL with a path.');
        }
        $keySet = null === $jwks ? null : ClientAssertions::members($jwks);
        if (null !== $jwks && (null === $keySet || !\is_array($keySet['keys'] ?? null) || [] === $keySet['keys'] || !array_is_list($keySet['keys']))) {
            throw OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, 'The jwks must be a JWK Set with at least one key.');
        }

        return [$method, $algorithm, \is_string($uri) ? $uri : null, $keySet];
    }

    /**
     * An https URL with a path, and no fragment, credentials or dot segments.
     */
    public static function isMetadataUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null) || '' === ($parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $path = $parts['path'] ?? '';
        if ('' === $path || '/' === $path) {
            return false;
        }

        return !array_any(explode('/', $path), static fn (string $segment): bool => '.' === $segment || '..' === $segment);
    }

    /**
     * @param array<mixed> $metadata
     *
     * @return list<string>
     *
     * @throws OAuthRefused
     */
    private function redirectUris(array $metadata, string $error): array
    {
        $uris = $metadata['redirect_uris'] ?? null;
        if (!\is_array($uris) || [] === $uris || \count($uris) > OAuthClient::MAX_REDIRECT_URIS) {
            throw new OAuthRefused($error, \sprintf('redirect_uris must list 1 to %d URIs.', OAuthClient::MAX_REDIRECT_URIS));
        }
        $valid = [];
        foreach ($uris as $uri) {
            if (!\is_string($uri) || !RedirectUri::isAllowed($uri)) {
                throw new OAuthRefused($error, 'Each redirect URI must be https, a loopback http URL or a private-use scheme, without a fragment.');
            }
            $valid[] = $uri;
        }

        return $valid;
    }
}

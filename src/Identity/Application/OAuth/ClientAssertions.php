<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\OAuth;

use Foresi\Identity\Domain\OAuth\ClientAuthMethod;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\UsedClientAssertion;
use Psr\Clock\ClockInterface;

/**
 * How a client proves itself at the token endpoint (ADR 0036). A public client
 * sends nothing more than PKCE. A private_key_jwt client sends a JWT it signed
 * with its private key (RFC 7523, 2.2), which is accepted only when a key it
 * publishes verifies the signature, it names the client as iss and sub, it is
 * meant for this server, it is current and short-lived, and its jti was never
 * seen. The keys are kept like the metadata document, for a day, and read again
 * sooner when an assertion names a key Foresi does not know.
 */
final readonly class ClientAssertions
{
    public const string TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
    /** Asymmetric algorithms only: a client has no shared secret. */
    public const array ALGORITHMS = ['RS256', 'RS384', 'RS512', 'PS256', 'ES256', 'ES384', 'EdDSA'];
    public const int MAX_LENGTH = 8192;
    /** The clocks of the client and of Foresi may differ by this much. */
    public const int LEEWAY_SECONDS = 60;
    /** An assertion expires within an hour of now, and was issued within the last hour. */
    public const int MAX_LIFETIME_SECONDS = 3600;
    /** An unknown key makes the keys be read again, but not more often than this. */
    public const int KEYS_REREAD_SECONDS = 300;

    public function __construct(
        private OAuthStore $store,
        private ClientKeySets $keySets,
        private ClientAssertionSignatures $signatures,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The client an assertion names as sub, read without checking it: RFC 7523
     * lets a request with an assertion leave out client_id. Empty when there is none.
     *
     * @param array<string, mixed> $parameters
     */
    public static function clientIdOf(array $parameters): string
    {
        $assertion = $parameters['client_assertion'] ?? null;
        $parts = \is_string($assertion) && \strlen($assertion) <= self::MAX_LENGTH ? explode('.', $assertion) : [];
        if (3 !== \count($parts)) {
            return '';
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $sub = \is_array($claims) ? ($claims['sub'] ?? null) : null;

        return \is_string($sub) ? $sub : '';
    }

    /**
     * @param array<string, mixed> $parameters the form-encoded body of the token request
     * @param list<string>         $audiences  what an assertion may name as aud: the issuer and the token endpoint
     *
     * @throws OAuthRefused
     */
    public function authenticate(OAuthClient $client, array $parameters, array $audiences): void
    {
        $type = $this->string($parameters, 'client_assertion_type');
        $assertion = $this->string($parameters, 'client_assertion');
        if (ClientAuthMethod::None === $client->authMethod()) {
            if ('' !== $type || '' !== $assertion) {
                throw $this->refused('The client is public: it proves itself with PKCE and sends no client assertion.');
            }

            return;
        }
        if ('' === $assertion) {
            throw $this->refused('The client authenticates with private_key_jwt: send client_assertion_type and client_assertion.');
        }
        if (self::TYPE !== $type) {
            throw $this->refused('The client_assertion_type must be '.self::TYPE.'.');
        }
        if (\strlen($assertion) > self::MAX_LENGTH) {
            throw $this->refused('The client assertion is too long.');
        }
        $now = $this->clock->now();
        $this->checkClaims($client, $this->verified($client, $assertion, $now), $audiences, $now);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OAuthRefused
     */
    private function verified(OAuthClient $client, string $assertion, \DateTimeImmutable $now): array
    {
        try {
            return $this->signatures->verify($assertion, $this->keys($client, $now, false), $client->signingAlg(), $now);
        } catch (UnknownSigningKey) {
            $readAt = $client->jwksReadAt();
            if (null !== $client->jwksUri() && (!$readAt instanceof \DateTimeImmutable || $readAt <= $now->modify(\sprintf('-%d seconds', self::KEYS_REREAD_SECONDS)))) {
                try {
                    return $this->signatures->verify($assertion, $this->keys($client, $now, true), $client->signingAlg(), $now);
                } catch (UnknownSigningKey) {
                }
            }

            throw $this->refused('The client assertion is signed with a key the client does not publish.');
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OAuthRefused
     */
    private function keys(OAuthClient $client, \DateTimeImmutable $now, bool $readAgain): array
    {
        $keys = $client->jwks();
        $uri = $client->jwksUri();
        $readAt = $client->jwksReadAt();
        $stale = !$readAt instanceof \DateTimeImmutable || $readAt <= $now->modify(\sprintf('-%d seconds', OAuthClients::METADATA_TTL_SECONDS));
        if (null !== $uri && ($readAgain || null === $keys || $stale)) {
            $keys = $this->keySets->fetchKeySet($uri);
            $client->keysRead($keys, $now);
            $this->store->flush();
        }

        return $keys ?? throw $this->refused('The client publishes no keys.');
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<string>         $audiences
     *
     * @throws OAuthRefused
     */
    private function checkClaims(OAuthClient $client, array $claims, array $audiences, \DateTimeImmutable $now): void
    {
        if (($claims['iss'] ?? null) !== $client->clientId() || ($claims['sub'] ?? null) !== $client->clientId()) {
            throw $this->refused('The client assertion must name the client_id as both iss and sub.');
        }
        $aud = $claims['aud'] ?? null;
        $named = \is_string($aud) ? [$aud] : (\is_array($aud) ? $aud : []);
        if (!array_any($named, static fn (mixed $value): bool => \is_string($value) && \in_array(rtrim($value, '/'), array_map(static fn (string $audience): string => rtrim($audience, '/'), $audiences), true))) {
            throw $this->refused('The client assertion is meant for another server: its aud must be the issuer or the token endpoint, '.implode(' or ', $audiences).'.');
        }
        $time = $now->getTimestamp();
        $exp = $claims['exp'] ?? null;
        if (!\is_int($exp) && !\is_float($exp)) {
            throw $this->refused('The client assertion has no exp.');
        }
        if ($exp <= $time - self::LEEWAY_SECONDS) {
            throw $this->refused('The client assertion has expired.');
        }
        if ($exp > $time + self::MAX_LIFETIME_SECONDS + self::LEEWAY_SECONDS) {
            throw $this->refused('The client assertion lives too long: its exp must be within an hour.');
        }
        $iat = $claims['iat'] ?? null;
        if (null !== $iat && (!\is_int($iat) && !\is_float($iat) || $iat > $time + self::LEEWAY_SECONDS || $iat < $time - self::MAX_LIFETIME_SECONDS - self::LEEWAY_SECONDS)) {
            throw $this->refused('The client assertion must have been issued within the last hour.');
        }
        $jti = $claims['jti'] ?? null;
        if (!\is_string($jti) || '' === $jti || \strlen($jti) > UsedClientAssertion::JTI_MAX_LENGTH) {
            throw $this->refused('The client assertion has no jti.');
        }
        $keepUntil = new \DateTimeImmutable('@'.(int) ceil($exp))->modify(\sprintf('+%d seconds', self::LEEWAY_SECONDS));
        if (!$this->store->useAssertion(new UsedClientAssertion($client->id(), $jti, $keepUntil), $now)) {
            throw $this->refused('The client assertion was used already.');
        }
    }

    /**
     * A JSON object as decoded into an array: its members with names, or null
     * when it is not an object.
     *
     * @return array<string, mixed>|null
     */
    public static function members(mixed $object): ?array
    {
        if (!\is_array($object) || (array_is_list($object) && [] !== $object)) {
            return null;
        }
        $members = [];
        foreach ($object as $name => $value) {
            if (\is_string($name)) {
                $members[$name] = $value;
            }
        }

        return $members;
    }

    private function refused(string $description): OAuthRefused
    {
        return new OAuthRefused(OAuthRefused::INVALID_CLIENT, $description);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function string(array $parameters, string $key): string
    {
        $value = $parameters[$key] ?? '';

        return \is_string($value) ? $value : '';
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\OAuth;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Foresi\Identity\Application\OAuth\ClientAssertions;
use Foresi\Identity\Application\OAuth\ClientAssertionSignatures;
use Foresi\Identity\Application\OAuth\OAuthRefused;
use Foresi\Identity\Application\OAuth\UnknownSigningKey;

/**
 * Checks client assertions with firebase/php-jwt (ADR 0036). The algorithm is
 * taken from the header only when it is one of the asymmetric ones Foresi
 * allows, and the key is chosen by kid among the signing keys of the set (RSA,
 * EC or OKP, never a shared secret), so a token cannot pick a weaker check.
 */
final readonly class FirebaseClientAssertionSignatures implements ClientAssertionSignatures
{
    private const array KEY_TYPES = ['RSA', 'EC', 'OKP'];

    public function verify(string $assertion, array $keySet, ?string $algorithm, \DateTimeImmutable $now): array
    {
        $header = $this->header($assertion);
        $alg = $header['alg'] ?? null;
        if (!\is_string($alg) || !\in_array($alg, ClientAssertions::ALGORITHMS, true)) {
            throw $this->refused('The client assertion must be signed with one of '.implode(', ', ClientAssertions::ALGORITHMS).'.');
        }
        if (null !== $algorithm && $alg !== $algorithm) {
            throw $this->refused('The client assertion must be signed with '.$algorithm.', the token_endpoint_auth_signing_alg of the client.');
        }
        $jwk = $this->jwk($keySet, $header['kid'] ?? null);
        if (isset($jwk['alg']) && $jwk['alg'] !== $alg) {
            throw $this->refused('The key named by the client assertion is for another algorithm than '.$alg.'.');
        }
        try {
            $key = JWK::parseKey($jwk, $alg);
        } catch (\Exception) {
            $key = null;
        }
        if (!$key instanceof Key) {
            throw $this->refused('The key named by the client assertion cannot be read.');
        }

        // The library reads the time and the leeway from static properties: set
        // them for this check only.
        [$timestamp, $leeway] = [JWT::$timestamp, JWT::$leeway];
        JWT::$timestamp = $now->getTimestamp();
        JWT::$leeway = ClientAssertions::LEEWAY_SECONDS;
        try {
            $claims = JWT::decode($assertion, $key);
        } catch (SignatureInvalidException) {
            throw $this->refused('The signature of the client assertion is not valid.');
        } catch (ExpiredException) {
            throw $this->refused('The client assertion has expired.');
        } catch (BeforeValidException) {
            throw $this->refused('The client assertion is not valid yet.');
        } catch (\Exception) {
            throw $this->refused('The client assertion is not a valid JWT.');
        } finally {
            JWT::$timestamp = $timestamp;
            JWT::$leeway = $leeway;
        }

        return ClientAssertions::members(json_decode((string) json_encode($claims), true)) ?? throw $this->refused('The client assertion is not a valid JWT.');
    }

    /**
     * @return array<mixed>
     */
    private function header(string $assertion): array
    {
        $parts = explode('.', $assertion);
        $header = 3 === \count($parts) ? json_decode(JWT::urlsafeB64Decode($parts[0]), true) : null;

        return \is_array($header) ? $header : throw $this->refused('The client assertion is not a valid JWT.');
    }

    /**
     * The signing key with the kid of the header, or the only one when the
     * header names none.
     *
     * @param array<string, mixed> $keySet
     *
     * @return array<string, mixed>
     */
    private function jwk(array $keySet, mixed $kid): array
    {
        $keys = \is_array($keySet['keys'] ?? null) ? $keySet['keys'] : [];
        $signing = [];
        foreach ($keys as $key) {
            $key = ClientAssertions::members($key);
            if (null !== $key && \in_array($key['kty'] ?? null, self::KEY_TYPES, true) && 'sig' === ($key['use'] ?? 'sig')) {
                $signing[] = $key;
            }
        }
        if (\is_string($kid)) {
            $found = array_find($signing, static fn (array $key): bool => ($key['kid'] ?? null) === $kid);

            return \is_array($found) ? $found : throw new UnknownSigningKey('No key of the client has the kid '.$kid.'.');
        }
        if (null !== $kid) {
            throw $this->refused('The kid of the client assertion is not a string.');
        }

        return match (\count($signing)) {
            0 => throw new UnknownSigningKey('The client publishes no signing key.'),
            1 => $signing[0],
            default => throw $this->refused('The client assertion names no kid, and the client publishes more than one key.'),
        };
    }

    private function refused(string $description): OAuthRefused
    {
        return new OAuthRefused(OAuthRefused::INVALID_CLIENT, $description);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\OAuth;

use Firebase\JWT\JWT;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\OAuth\ClientAssertions;
use Foresi\Identity\Application\OAuth\ClientKeySets;
use Foresi\Identity\Application\OAuth\ClientMetadataDocuments;
use Foresi\Identity\Application\OAuth\OAuthClients;
use Foresi\Identity\Application\OAuth\OAuthRefused;
use Foresi\Identity\Application\OAuth\OAuthTokens;
use Foresi\Identity\Application\OAuth\TokenResponse;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\ApiTokenSecret;
use Foresi\Identity\Domain\OAuth\AuthorizationCode;
use Foresi\Identity\Domain\OAuth\ClientAuthMethod;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\OAuthClientKind;
use Foresi\Identity\Domain\OAuth\Pkce;
use Foresi\Identity\Domain\OAuth\RefreshToken;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Infrastructure\OAuth\FirebaseClientAssertionSignatures;
use Foresi\Tests\Identity\Support\InMemoryApiTokens;
use Foresi\Tests\Identity\Support\InMemoryOAuthStore;
use Foresi\Tests\Identity\Support\WorkApiResources;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The token endpoint without HTTP (ADR 0036): a code becomes a connection, a
 * refresh renews it, and a secret presented twice ends it. A private_key_jwt
 * client proves itself with a signed client assertion as well.
 */
final class OAuthTokensTest extends TestCase
{
    private const string RESOURCE = 'https://foresi.example.com/mcp';
    private const string REDIRECT = 'https://client.example.com/callback';
    private const string USER = '019a0000-0000-7000-8000-000000000001';
    private const string ISSUER = 'https://foresi.example.com';
    private const string TOKEN_ENDPOINT = 'https://foresi.example.com/oauth/token';
    private const string SIGNED = 'https://chatgpt.example.com/oauth/client.json';
    private const string JWKS_URI = 'https://chatgpt.example.com/oauth/jwks.json';

    /** @var array<string, \OpenSSLAsymmetricKey> the RSA keys of the tests, by kid */
    private static array $keys = [];

    private InMemoryOAuthStore $store;
    private InMemoryApiTokens $tokens;
    private MockClock $clock;
    private OAuthClient $client;
    private ?Role $role = Role::Member;
    private string $verifier;
    private OAuthClient $signedClient;

    /** @var list<string> the kids the client publishes at its jwks_uri */
    private array $published = ['one'];

    /** @var list<string> the jwks_uri reads */
    public array $keyReads = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryOAuthStore();
        $this->tokens = new InMemoryApiTokens();
        $this->clock = new MockClock('2026-11-18 10:00:00');
        $this->client = new OAuthClient('foresi_client_one', OAuthClientKind::Registered, 'Example Client', [self::REDIRECT], $this->clock->now());
        $this->store->addClient($this->client);
        $this->store->addClient(new OAuthClient('foresi_client_two', OAuthClientKind::Registered, 'Other', [self::REDIRECT], $this->clock->now()));
        $this->verifier = str_repeat('v', 43);
        $this->signedClient = new OAuthClient(self::SIGNED, OAuthClientKind::Metadata, 'ChatGPT', [self::REDIRECT], $this->clock->now());
        $this->signedClient->authenticateWith(ClientAuthMethod::PrivateKeyJwt, 'RS256', self::JWKS_URI, null, $this->clock->now());
        $this->store->addClient($this->signedClient);
    }

    public function testAPrivateKeyJwtClientConnectsAndRefreshesWithSignedAssertions(): void
    {
        $first = $this->grant($this->signedExchange($this->code(client: $this->signedClient)));

        self::assertCount(1, $this->tokens->tokens);
        self::assertSame($this->signedClient->id(), $this->tokens->tokens[0]->oauthClientId());
        self::assertSame([self::JWKS_URI], $this->keyReads);
        self::assertSame(['one'], self::kids($this->signedClient->jwks()));

        $second = $this->grant([...$this->signedParameters(['aud' => [self::TOKEN_ENDPOINT]]), 'grant_type' => 'refresh_token', 'refresh_token' => $first->refreshToken]);

        self::assertNotSame($first->accessToken, $second->accessToken);
        self::assertSame([self::JWKS_URI], $this->keyReads, 'The keys are kept for a day.');
        self::assertCount(2, $this->store->assertions);
    }

    public function testAnAssertionMayStandForTheClientId(): void
    {
        $parameters = $this->signedExchange($this->code(client: $this->signedClient));
        unset($parameters['client_id']);

        $this->grant($parameters);

        self::assertCount(1, $this->tokens->tokens);
    }

    public function testRotatedKeysAreReadAgain(): void
    {
        $this->grant($this->signedExchange($this->code(client: $this->signedClient)));
        $this->published = ['two'];
        $this->clock->sleep(ClientAssertions::KEYS_REREAD_SECONDS);

        $this->grant($this->signedExchange($this->code(client: $this->signedClient), kid: 'two'));

        self::assertCount(2, $this->tokens->tokens);
        self::assertSame([self::JWKS_URI, self::JWKS_URI], $this->keyReads);
    }

    public function testAnUnknownKeyIsNotReadAgainAtOnce(): void
    {
        $this->grant($this->signedExchange($this->code(client: $this->signedClient)));
        $this->published = ['two'];

        $refused = $this->refused($this->signedExchange($this->code(client: $this->signedClient), kid: 'two'));

        self::assertSame('The client assertion is signed with a key the client does not publish.', $refused->description);
        self::assertSame([self::JWKS_URI], $this->keyReads);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedAssertions(): iterable
    {
        yield 'no assertion' => [['client_assertion' => null], 'The client authenticates with private_key_jwt: send client_assertion_type and client_assertion.'];
        yield 'another assertion type' => [['client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:saml2-bearer'], 'The client_assertion_type must be urn:ietf:params:oauth:client-assertion-type:jwt-bearer.'];
        yield 'not a JWT' => [['client_assertion' => 'not.a.jwt'], 'The client assertion is not a valid JWT.'];
        yield 'a bad signature' => [['signer' => 'other'], 'The signature of the client assertion is not valid.'];
        yield 'an unknown key' => [['kid' => 'other'], 'The client assertion is signed with a key the client does not publish.'];
        yield 'a symmetric algorithm' => [['hmac' => true], 'The client assertion must be signed with one of RS256, RS384, RS512, PS256, ES256, ES384, EdDSA.'];
        yield 'another algorithm than the client named' => [['alg' => 'RS384'], 'The client assertion must be signed with RS256, the token_endpoint_auth_signing_alg of the client.'];
        yield 'another audience' => [['claims' => ['aud' => 'https://other.example.com']], 'The client assertion is meant for another server: its aud must be the issuer or the token endpoint, '.self::ISSUER.' or '.self::TOKEN_ENDPOINT.'.'];
        yield 'no audience' => [['claims' => ['aud' => null]], 'The client assertion is meant for another server: its aud must be the issuer or the token endpoint, '.self::ISSUER.' or '.self::TOKEN_ENDPOINT.'.'];
        yield 'another issuer' => [['claims' => ['iss' => 'https://evil.example.com/client.json']], 'The client assertion must name the client_id as both iss and sub.'];
        yield 'another subject' => [['claims' => ['sub' => 'https://evil.example.com/client.json']], 'The client assertion must name the client_id as both iss and sub.'];
        yield 'expired' => [['claims' => ['exp' => -61, 'iat' => -120]], 'The client assertion has expired.'];
        yield 'no expiry' => [['claims' => ['exp' => null]], 'The client assertion has no exp.'];
        yield 'living too long' => [['claims' => ['exp' => 7200]], 'The client assertion lives too long: its exp must be within an hour.'];
        yield 'issued long ago' => [['claims' => ['iat' => -7200]], 'The client assertion must have been issued within the last hour.'];
        yield 'not valid yet' => [['claims' => ['nbf' => 600]], 'The client assertion is not valid yet.'];
        yield 'no jti' => [['claims' => ['jti' => null]], 'The client assertion has no jti.'];
    }

    /**
     * @param array{client_assertion?: ?string, client_assertion_type?: string, signer?: string, kid?: string, hmac?: bool, alg?: string, claims?: array<string, mixed>} $change
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedAssertions')]
    public function testAnAssertionOutsideTheRulesIsRefused(array $change, string $description): void
    {
        $parameters = $this->signedExchange($this->code(client: $this->signedClient), $change['claims'] ?? [], $change['kid'] ?? 'one', $change['signer'] ?? null, $change['alg'] ?? 'RS256', $change['hmac'] ?? false);
        foreach (['client_assertion', 'client_assertion_type'] as $key) {
            if (\array_key_exists($key, $change)) {
                $parameters[$key] = $change[$key];
                $parameters = array_filter($parameters, static fn (?string $value): bool => null !== $value);
            }
        }

        $refused = $this->refused($parameters);

        self::assertSame(OAuthRefused::INVALID_CLIENT, $refused->error);
        self::assertSame($description, $refused->description);
        self::assertSame([], $this->tokens->tokens);
        self::assertFalse($this->store->codes[0]->isUsed());
    }

    public function testAnAssertionIsAcceptedOnce(): void
    {
        $parameters = $this->signedExchange('a code that is not valid');

        self::assertSame(OAuthRefused::INVALID_GRANT, $this->refused($parameters)->error, 'The client proved itself; the code is what fails.');
        $replayed = $this->refused($parameters);

        self::assertSame(OAuthRefused::INVALID_CLIENT, $replayed->error);
        self::assertSame('The client assertion was used already.', $replayed->description);
    }

    public function testAReplayedJtiIsForgottenOnceItsAssertionHasExpired(): void
    {
        $this->refused($this->signedExchange('a code that is not valid', ['jti' => 'same', 'exp' => 60]));
        $this->clock->sleep(60 + ClientAssertions::LEEWAY_SECONDS + 1);

        self::assertSame(OAuthRefused::INVALID_GRANT, $this->refused($this->signedExchange('a code that is not valid', ['jti' => 'same']))->error);
        self::assertCount(1, $this->store->assertions);
    }

    public function testAPublicClientSendsNoAssertion(): void
    {
        $parameters = [...$this->exchangeParameters($this->code()), 'client_assertion_type' => ClientAssertions::TYPE, 'client_assertion' => 'x.y.z'];

        $refused = $this->refused($parameters);

        self::assertSame(OAuthRefused::INVALID_CLIENT, $refused->error);
        self::assertSame('The client is public: it proves itself with PKCE and sends no client assertion.', $refused->description);
    }

    public function testACodeBecomesAConnection(): void
    {
        $secret = $this->code();

        $response = $this->exchange($secret);

        self::assertStringStartsWith(ApiTokenSecret::OAUTH_PREFIX, $response->accessToken);
        self::assertStringStartsWith(RefreshToken::PREFIX, $response->refreshToken);
        self::assertSame(OAuthTokens::ACCESS_LIFETIME_SECONDS, $response->expiresIn);
        self::assertSame(['read', 'contacts:write'], $this->values($response->scopes));
        self::assertCount(1, $this->tokens->tokens);
        $token = $this->tokens->tokens[0];
        self::assertSame(self::USER, $token->userId());
        self::assertSame('Example Client', $token->name());
        self::assertSame($this->client->id(), $token->oauthClientId());
        self::assertSame(ApiTokenSecret::lastFour($response->accessToken), $token->lastFour());
        self::assertEquals(new \DateTimeImmutable('2026-11-18 11:00:00'), $token->expiresAt());
        self::assertSame(1, $this->tokens->flushes);
        self::assertSame([$this->store->codes[0]->id() => $token->id()], $this->store->attached);
        self::assertTrue($this->store->codes[0]->isUsed());
        self::assertCount(1, $this->store->refreshTokens);
        self::assertSame($token->id(), $this->store->refreshTokens[0]->apiTokenId());
    }

    public function testTheGrantTypeIsRequired(): void
    {
        self::assertSame(OAuthRefused::INVALID_REQUEST, $this->refused([])->error);
        self::assertSame(OAuthRefused::UNSUPPORTED_GRANT_TYPE, $this->refused(['grant_type' => 'password'])->error);
    }

    public function testACodeOfAnotherClientIsNotValid(): void
    {
        $secret = $this->code();

        $refused = $this->refused($this->exchangeParameters($secret, ['client_id' => 'foresi_client_two']));

        self::assertSame('The authorization code is not valid.', $refused->description);
        self::assertSame([], $this->tokens->tokens);
    }

    public function testACodeIsBoundToItsRedirectVerifierAndResource(): void
    {
        $secret = $this->code();

        self::assertSame('The redirect_uri differs from that of the authorization request.', $this->refused($this->exchangeParameters($secret, ['redirect_uri' => self::REDIRECT.'/x']))->description);
        self::assertSame('The code_verifier does not match the code_challenge.', $this->refused($this->exchangeParameters($secret, ['code_verifier' => str_repeat('w', 43)]))->description);
        $target = $this->refused($this->exchangeParameters($secret, ['resource' => 'https://other.example.com/mcp']));
        self::assertSame(OAuthRefused::INVALID_TARGET, $target->error);
        self::assertSame('The resource must be the URL of the MCP server, '.self::RESOURCE.'.', $target->description);
        self::assertSame([], $this->tokens->tokens);
    }

    public function testAnExpiredCodeIsRefused(): void
    {
        $secret = $this->code();
        $this->clock->sleep(AuthorizationCode::LIFETIME_SECONDS);

        self::assertSame('The authorization code has expired.', $this->refused($this->exchangeParameters($secret))->description);
    }

    public function testACodeUsedTwiceEndsTheConnection(): void
    {
        $secret = $this->code();
        $this->exchange($secret);
        $this->clock->sleep(AuthorizationCode::LIFETIME_SECONDS);

        $refused = $this->refused($this->exchangeParameters($secret));

        self::assertSame(OAuthRefused::INVALID_GRANT, $refused->error);
        self::assertSame('The authorization code was used already.', $refused->description);
        self::assertEquals($this->clock->now(), $this->tokens->tokens[0]->revokedAt());
    }

    public function testACodeClaimedByAnotherExchangeIsRefused(): void
    {
        $secret = $this->code();
        $this->store->lostRace = $this->store->codes[0]->id();

        self::assertSame('The authorization code was used already.', $this->refused($this->exchangeParameters($secret))->description);
        self::assertSame([], $this->tokens->tokens);
    }

    public function testACodeOfSomeoneWhoLeftIsRefused(): void
    {
        $this->role = null;

        self::assertSame('The person is no longer in the organisation.', $this->refused($this->exchangeParameters($this->code()))->description);
        self::assertSame([], $this->tokens->tokens);
    }

    public function testAGuestsCodeBecomesAConnectionWithTheScopesAGuestMayHold(): void
    {
        $this->role = Role::Guest;

        $response = $this->exchange($this->code());

        self::assertSame(['projects:read', 'tasks:read'], $this->values($response->scopes));
        self::assertSame(['projects:read', 'tasks:read'], $this->values($this->tokens->tokens[0]->scopes()));
    }

    public function testAGuestsCodeWithNothingAGuestMayHoldIsRefused(): void
    {
        $this->role = Role::Guest;

        self::assertSame('A guest may hold none of the scopes of this connection.', $this->refused($this->exchangeParameters($this->code([ApiScope::from('contacts:write')])))->description);
        self::assertSame([], $this->tokens->tokens);
    }

    public function testARefreshRenewsTheSameConnection(): void
    {
        $first = $this->exchange($this->code());
        $this->clock->sleep(600);

        $second = $this->grant($this->refreshParameters($first->refreshToken, ['scope' => 'contacts:read read', 'resource' => self::RESOURCE.'/']));

        self::assertNotSame($first->accessToken, $second->accessToken);
        self::assertNotSame($first->refreshToken, $second->refreshToken);
        self::assertSame(['read', 'contacts:write'], $this->values($second->scopes));
        $token = $this->tokens->tokens[0];
        self::assertCount(1, $this->tokens->rotations);
        self::assertSame([$token->id(), ApiTokenSecret::hash($second->accessToken), ApiTokenSecret::lastFour($second->accessToken)], \array_slice($this->tokens->rotations[0], 0, 3));
        self::assertEquals(new \DateTimeImmutable('2026-11-18 11:10:00'), $this->tokens->rotations[0][3]);
        self::assertTrue($this->store->refreshTokens[0]->isUsed());
        self::assertCount(2, $this->store->refreshTokens);
    }

    public function testARefreshTokenOfAnotherClientOrConnectionIsNotValid(): void
    {
        $first = $this->exchange($this->code());

        self::assertSame('The refresh token is not valid.', $this->refused($this->refreshParameters($first->refreshToken, ['client_id' => 'foresi_client_two']))->description);
        self::assertSame('The refresh token is not valid.', $this->refused($this->refreshParameters('not-a-refresh-token'))->description);
        self::assertSame('The refresh token is not valid.', $this->refused($this->refreshParameters(RefreshToken::PREFIX.'unknown'))->description);
        $this->tokens->tokens = [];
        self::assertSame('The refresh token is not valid.', $this->refused($this->refreshParameters($first->refreshToken))->description);
    }

    public function testARefreshTokenUsedTwiceEndsTheConnection(): void
    {
        $first = $this->exchange($this->code());
        $this->grant($this->refreshParameters($first->refreshToken));

        $refused = $this->refused($this->refreshParameters($first->refreshToken));

        self::assertSame('The refresh token was used already; the connection is revoked.', $refused->description);
        self::assertNotNull($this->tokens->tokens[0]->revokedAt());
    }

    public function testARefreshClaimedByAnotherRequestEndsTheConnection(): void
    {
        $first = $this->exchange($this->code());
        $this->store->lostRace = $this->store->refreshTokens[0]->id();

        self::assertSame('The refresh token was used already; the connection is revoked.', $this->refused($this->refreshParameters($first->refreshToken))->description);
        self::assertNotNull($this->tokens->tokens[0]->revokedAt());
        self::assertSame([], $this->tokens->rotations);
    }

    public function testARevokedOrExpiredConnectionIsNotRefreshed(): void
    {
        $first = $this->exchange($this->code());
        $this->clock->sleep(RefreshToken::LIFETIME_DAYS * 86400);
        self::assertSame('The refresh token has expired.', $this->refused($this->refreshParameters($first->refreshToken))->description);

        $this->tokens->tokens[0]->revoke(null, $this->clock->now());
        self::assertSame('The connection has been revoked.', $this->refused($this->refreshParameters($first->refreshToken))->description);
        self::assertSame([], $this->tokens->rotations);
    }

    public function testARefreshKeepsToTheResourceAndTheScopes(): void
    {
        $first = $this->exchange($this->code());

        self::assertSame(OAuthRefused::INVALID_TARGET, $this->refused($this->refreshParameters($first->refreshToken, ['resource' => 'https://other.example.com/mcp']))->error);
        self::assertSame('A refresh cannot add scopes.', $this->refused($this->refreshParameters($first->refreshToken, ['scope' => 'read write']))->description);
        self::assertSame('A refresh cannot add scopes.', $this->refused($this->refreshParameters($first->refreshToken, ['scope' => 'bogus!']))->description);
        self::assertFalse($this->store->refreshTokens[0]->isUsed());
    }

    public function testARefreshOfSomeoneWhoLeftIsRefused(): void
    {
        $first = $this->exchange($this->code());
        $this->role = null;

        self::assertSame('The person is no longer in the organisation.', $this->refused($this->refreshParameters($first->refreshToken))->description);
        self::assertSame([], $this->tokens->rotations);
    }

    public function testARefreshOfSomeoneWhoBecameAGuestCannotWidenTheScopes(): void
    {
        $first = $this->exchange($this->code());
        $this->role = Role::Guest;

        self::assertSame('A refresh cannot add scopes.', $this->refused($this->refreshParameters($first->refreshToken, ['scope' => 'contacts:read']))->description);
        self::assertSame('A refresh cannot add scopes.', $this->refused($this->refreshParameters($first->refreshToken, ['scope' => 'tasks:write']))->description);
        $second = $this->grant($this->refreshParameters($first->refreshToken, ['scope' => 'tasks:read']));

        self::assertSame(['projects:read', 'tasks:read'], $this->values($second->scopes));
    }

    /**
     * @param list<ApiScope>|null $scopes
     */
    private function code(?array $scopes = null, ?OAuthClient $client = null): string
    {
        $secret = ApiTokenSecret::random();
        $this->store->addCode(new AuthorizationCode(ApiTokenSecret::hash($secret), ($client ?? $this->client)->id(), self::USER, self::REDIRECT, Pkce::challenge($this->verifier), $scopes ?? [ApiScope::read(), ApiScope::from('contacts:write')], self::RESOURCE, $this->clock->now()));

        return $secret;
    }

    private function exchange(string $secret): TokenResponse
    {
        return $this->grant($this->exchangeParameters($secret));
    }

    /**
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    private function exchangeParameters(string $secret, array $changes = []): array
    {
        return [...['grant_type' => 'authorization_code', 'client_id' => 'foresi_client_one', 'code' => $secret, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $this->verifier, 'resource' => self::RESOURCE], ...$changes];
    }

    /**
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    private function refreshParameters(string $secret, array $changes = []): array
    {
        return [...['grant_type' => 'refresh_token', 'client_id' => 'foresi_client_one', 'refresh_token' => $secret], ...$changes];
    }

    /**
     * The parameters of a code exchange by the private_key_jwt client, with an
     * assertion whose claims are changed as given: a time is in seconds from now,
     * null leaves the claim out.
     *
     * @param array<string, mixed> $claims
     *
     * @return array<string, string>
     */
    private function signedExchange(string $code, array $claims = [], string $kid = 'one', ?string $signer = null, string $alg = 'RS256', bool $hmac = false): array
    {
        return [...$this->exchangeParameters($code, ['client_id' => self::SIGNED]), ...$this->signedParameters($claims, $kid, $signer, $alg, $hmac)];
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array<string, string>
     */
    private function signedParameters(array $claims = [], string $kid = 'one', ?string $signer = null, string $alg = 'RS256', bool $hmac = false): array
    {
        $now = $this->clock->now()->getTimestamp();
        $payload = [...['iss' => self::SIGNED, 'sub' => self::SIGNED, 'aud' => self::ISSUER, 'iat' => 0, 'exp' => 300, 'jti' => bin2hex(random_bytes(8))], ...$claims];
        foreach (['iat', 'exp', 'nbf'] as $time) {
            if (\is_int($payload[$time] ?? null)) {
                $payload[$time] += $now;
            }
        }
        $payload = array_filter($payload, static fn (mixed $value): bool => null !== $value);
        $assertion = $hmac
            ? JWT::encode($payload, self::details($kid)['key'], 'HS256', $kid)
            : JWT::encode($payload, $this->privatePem($signer ?? $kid), $alg, $kid);

        return ['client_id' => self::SIGNED, 'client_assertion_type' => ClientAssertions::TYPE, 'client_assertion' => $assertion];
    }

    private static function key(string $kid): \OpenSSLAsymmetricKey
    {
        if (!isset(self::$keys[$kid])) {
            $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            self::$keys[$kid] = false !== $key ? $key : throw new \RuntimeException('No RSA key.');
        }

        return self::$keys[$kid];
    }

    /**
     * @return array{key: string, rsa: array{n: string, e: string}}
     */
    private static function details(string $kid): array
    {
        $details = openssl_pkey_get_details(self::key($kid));
        $key = \is_array($details) ? ($details['key'] ?? null) : null;
        $rsa = \is_array($details) && \is_array($details['rsa'] ?? null) ? $details['rsa'] : [];
        $n = $rsa['n'] ?? null;
        $e = $rsa['e'] ?? null;
        if (!\is_string($key) || !\is_string($n) || !\is_string($e)) {
            throw new \RuntimeException('No RSA details.');
        }

        return ['key' => $key, 'rsa' => ['n' => $n, 'e' => $e]];
    }

    /**
     * @param array<string, mixed>|null $jwks
     *
     * @return list<mixed>
     */
    public static function kids(?array $jwks): array
    {
        $keys = \is_array($jwks['keys'] ?? null) ? $jwks['keys'] : [];

        return array_values(array_map(static fn (mixed $key): mixed => \is_array($key) ? ($key['kid'] ?? null) : null, $keys));
    }

    private function privatePem(string $kid): string
    {
        openssl_pkey_export(self::key($kid), $pem);

        return \is_string($pem) ? $pem : throw new \RuntimeException('No PEM.');
    }

    /**
     * The JWK Set at the jwks_uri.
     *
     * @return array<string, mixed>
     */
    public function publishedKeys(string $url): array
    {
        $this->keyReads[] = $url;
        $base64url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['keys' => array_map(static function (string $kid) use ($base64url): array {
            $rsa = self::details($kid)['rsa'];

            return [
                'kty' => 'RSA',
                'kid' => $kid,
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => $base64url($rsa['n']),
                'e' => $base64url($rsa['e']),
            ];
        }, $this->published)];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function grant(array $parameters): TokenResponse
    {
        return $this->service()->grant($parameters, self::RESOURCE, [self::ISSUER, self::TOKEN_ENDPOINT]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function refused(array $parameters): OAuthRefused
    {
        try {
            $this->grant($parameters);
        } catch (OAuthRefused $refused) {
            return $refused;
        }
        self::fail('The grant is refused.');
    }

    /**
     * @param list<ApiScope> $scopes
     *
     * @return list<string>
     */
    private function values(array $scopes): array
    {
        return array_map(static fn (ApiScope $scope): string => $scope->value, $scopes);
    }

    private function service(): OAuthTokens
    {
        $memberships = self::createStub(MembershipDirectory::class);
        $memberships->method('roleOf')->willReturn($this->role);
        $memberships->method('organisationOf')->willReturn(null);

        $test = $this;
        $keySets = new readonly class($test) implements ClientKeySets {
            public function __construct(private OAuthTokensTest $test)
            {
            }

            public function fetchKeySet(string $url): array
            {
                return $this->test->publishedKeys($url);
            }
        };
        $assertions = new ClientAssertions($this->store, $keySets, new FirebaseClientAssertionSignatures(), $this->clock);

        return new OAuthTokens(new OAuthClients($this->store, self::createStub(ClientMetadataDocuments::class), $this->clock), $this->store, $this->tokens, $memberships, $this->clock, WorkApiResources::guestScopes(), $assertions);
    }
}

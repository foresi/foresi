<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\OAuth;

use Foresi\Identity\Application\OAuth\ClientAssertions;
use Foresi\Identity\Application\OAuth\ClientAssertionSignatures;
use Foresi\Identity\Application\OAuth\ClientKeySets;
use Foresi\Identity\Application\OAuth\OAuthClients;
use Foresi\Identity\Application\OAuth\OAuthRefused;
use Foresi\Identity\Application\OAuth\UnknownSigningKey;
use Foresi\Identity\Domain\OAuth\ClientAuthMethod;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\OAuthClientKind;
use Foresi\Identity\Domain\OAuth\UsedClientAssertion;
use Foresi\Tests\Identity\Support\InMemoryOAuthStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The claims of a client assertion at their limits, and when the keys of a
 * client are read again (ADR 0053). The signature is taken as checked here;
 * OAuthTokensTest signs real assertions.
 */
final class ClientAssertionsTest extends TestCase implements ClientAssertionSignatures, ClientKeySets
{
    private const string CLIENT = 'https://chatgpt.example.com/oauth/client.json';
    private const string JWKS_URI = 'https://chatgpt.example.com/oauth/jwks.json';
    private const array AUDIENCES = ['https://foresi.example.com', 'https://foresi.example.com/oauth/token'];

    private InMemoryOAuthStore $store;
    private MockClock $clock;
    private OAuthClient $client;
    private int $reads = 0;
    private bool $unknownKey = false;

    /** @var array<string, mixed> */
    private array $claims = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryOAuthStore();
        $this->clock = new MockClock('2026-12-04 10:00:00');
        $this->client = new OAuthClient(self::CLIENT, OAuthClientKind::Metadata, 'ChatGPT', ['https://chatgpt.example.com/cb'], $this->clock->now());
        $this->client->authenticateWith(ClientAuthMethod::PrivateKeyJwt, null, self::JWKS_URI, null, $this->clock->now());
    }

    public function verify(string $assertion, array $keySet, ?string $algorithm, \DateTimeImmutable $now): array
    {
        if ($this->unknownKey) {
            throw new UnknownSigningKey('Unknown.');
        }

        return $this->claims;
    }

    public function fetchKeySet(string $url): array
    {
        ++$this->reads;

        return ['keys' => [['kty' => 'RSA', 'kid' => (string) $this->reads]]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function acceptedClaims(): iterable
    {
        yield 'aud the issuer' => [[]];
        yield 'aud the token endpoint, in a list' => [['aud' => ['https://other.example.com', self::AUDIENCES[1]]]];
        yield 'exp at the end of the leeway' => [['exp' => -59]];
        yield 'exp an hour and the leeway ahead' => [['exp' => 3660]];
        yield 'iat at the start of the leeway ahead' => [['iat' => 60]];
        yield 'iat an hour and the leeway ago' => [['iat' => -3660]];
        yield 'no iat' => [['iat' => null]];
        yield 'jti of the longest length' => [['jti' => str_repeat('j', UsedClientAssertion::JTI_MAX_LENGTH)]];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('acceptedClaims')]
    public function testClaimsAtTheirLimitsAreAccepted(array $claims): void
    {
        $this->assertions()->authenticate($this->client, $this->parameters($claims), self::AUDIENCES);

        self::assertCount(1, $this->store->assertions);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedClaims(): iterable
    {
        yield 'aud with a slash more' => [['aud' => self::AUDIENCES[0].'/'], 'The client assertion is meant for another server: its aud must be the issuer or the token endpoint, '.implode(' or ', self::AUDIENCES).'.'];
        yield 'exp past the leeway' => [['exp' => -60], 'The client assertion has expired.'];
        yield 'exp in fractions' => [['exp' => 300.5], 'The client assertion has no exp.'];
        yield 'exp past an hour and the leeway' => [['exp' => 3661], 'The client assertion lives too long: its exp must be within an hour.'];
        yield 'iat past the leeway ahead' => [['iat' => 61], 'The client assertion must have been issued within the last hour.'];
        yield 'iat longer ago than an hour and the leeway' => [['iat' => -3661], 'The client assertion must have been issued within the last hour.'];
        yield 'iat in fractions' => [['iat' => 0.5], 'The client assertion must have been issued within the last hour.'];
        yield 'an empty jti' => [['jti' => ''], 'The client assertion has no jti.'];
        yield 'a jti too long' => [['jti' => str_repeat('j', UsedClientAssertion::JTI_MAX_LENGTH + 1)], 'The client assertion has no jti.'];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('refusedClaims')]
    public function testClaimsPastTheirLimitsAreRefused(array $claims, string $description): void
    {
        $refused = $this->refused($this->parameters($claims));

        self::assertSame($description, $refused->description);
        self::assertSame([], $this->store->assertions);
    }

    public function testAnAssertionIsKeptUntilItExpiresAndTheLeeway(): void
    {
        $this->assertions()->authenticate($this->client, $this->parameters(['exp' => 300]), self::AUDIENCES);

        self::assertEquals($this->clock->now()->modify('+360 seconds'), $this->store->assertions[0]->expiresAt());
    }

    public function testTheLengthOfAnAssertionIsLimited(): void
    {
        $parameters = $this->parameters();
        $parameters['client_assertion'] = str_pad('x.y.', ClientAssertions::MAX_LENGTH, 'z');
        $this->assertions()->authenticate($this->client, $parameters, self::AUDIENCES);

        $parameters['client_assertion'] .= 'z';
        self::assertSame('The client assertion is too long.', $this->refused($parameters)->description);
    }

    public function testAPublicClientSendsNeitherPart(): void
    {
        $public = new OAuthClient('https://claude.example.com/client.json', OAuthClientKind::Metadata, 'Claude', ['https://claude.example.com/cb'], $this->clock->now());
        $this->assertions()->authenticate($public, [], self::AUDIENCES);

        foreach ([['client_assertion_type' => ClientAssertions::TYPE], ['client_assertion' => 'x.y.z']] as $parameters) {
            try {
                $this->assertions()->authenticate($public, $parameters, self::AUDIENCES);
                self::fail('A public client sent an assertion.');
            } catch (OAuthRefused $refused) {
                self::assertSame('The client is public: it proves itself with PKCE and sends no client assertion.', $refused->description);
            }
        }
    }

    public function testTheKeysAreReadOnceADayAndKept(): void
    {
        $this->authenticate();
        self::assertSame(1, $this->reads);
        self::assertSame(1, $this->store->flushes);

        $this->clock->sleep(OAuthClients::METADATA_TTL_SECONDS - 1);
        $this->authenticate();
        self::assertSame(1, $this->reads);

        $this->clock->sleep(1);
        $this->authenticate();
        self::assertSame(2, $this->reads);
        self::assertSame(2, $this->store->flushes);
        self::assertSame(['2'], OAuthTokensTest::kids($this->client->jwks()));
    }

    public function testInlineKeysAreNeverRead(): void
    {
        $this->client->authenticateWith(ClientAuthMethod::PrivateKeyJwt, null, null, ['keys' => [['kty' => 'RSA']]], $this->clock->now());
        $this->clock->sleep(2 * OAuthClients::METADATA_TTL_SECONDS);

        $this->authenticate();

        self::assertSame(0, $this->reads);
    }

    public function testAnUnknownKeyIsReadAgainAfterFiveMinutesOnly(): void
    {
        $this->authenticate();
        $this->unknownKey = true;
        $this->clock->sleep(ClientAssertions::KEYS_REREAD_SECONDS - 1);
        self::assertSame('The client assertion is signed with a key the client does not publish.', $this->refused($this->parameters())->description);
        self::assertSame(1, $this->reads);

        $this->clock->sleep(1);
        $this->refused($this->parameters());
        self::assertSame(2, $this->reads);
    }

    public function testTheClientIdComesFromTheSubOfAnAssertion(): void
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode(['sub' => self::CLIENT])), '+/', '-_'), '=');

        self::assertSame(self::CLIENT, ClientAssertions::clientIdOf(['client_assertion' => 'e30.'.$payload.'.sig']));
        self::assertSame('', ClientAssertions::clientIdOf(['client_assertion' => 'e30.'.$payload]));
        self::assertSame('', ClientAssertions::clientIdOf(['client_assertion' => 'e30.'.$payload.'.sig.more']));
        self::assertSame('', ClientAssertions::clientIdOf(['client_assertion' => ['e30', $payload, 'sig']]));
        self::assertSame('', ClientAssertions::clientIdOf([]));
    }

    public function testMembersAreThoseOfAJsonObject(): void
    {
        self::assertSame([], ClientAssertions::members([]));
        self::assertSame(['a' => 1], ClientAssertions::members(['a' => 1, 2 => 'b']));
        self::assertNull(ClientAssertions::members([1, 2]));
        self::assertNull(ClientAssertions::members('{}'));
    }

    private function authenticate(): void
    {
        $this->assertions()->authenticate($this->client, $this->parameters(), self::AUDIENCES);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function refused(array $parameters): OAuthRefused
    {
        try {
            $this->assertions()->authenticate($this->client, $parameters, self::AUDIENCES);
        } catch (OAuthRefused $refused) {
            self::assertSame(OAuthRefused::INVALID_CLIENT, $refused->error);

            return $refused;
        }
        self::fail('The assertion was accepted.');
    }

    /**
     * Claims changed as given, times in seconds from now; null leaves one out.
     *
     * @param array<string, mixed> $claims
     *
     * @return array<string, string>
     */
    private function parameters(array $claims = []): array
    {
        $claims = [...['iss' => self::CLIENT, 'sub' => self::CLIENT, 'aud' => self::AUDIENCES[0], 'iat' => 0, 'exp' => 300, 'jti' => bin2hex(random_bytes(8))], ...$claims];
        foreach (['iat', 'exp'] as $time) {
            if (\is_int($claims[$time]) || \is_float($claims[$time])) {
                $claims[$time] += $this->clock->now()->getTimestamp();
            }
        }
        $this->claims = array_filter($claims, static fn (mixed $value): bool => null !== $value);

        return ['client_assertion_type' => ClientAssertions::TYPE, 'client_assertion' => 'x.y.z'];
    }

    private function assertions(): ClientAssertions
    {
        return new ClientAssertions($this->store, $this, $this, $this->clock);
    }
}

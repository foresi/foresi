<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure\OpenId;

use Firebase\JWT\JWT;
use Foresi\Identity\Application\Provider\AttemptPurpose;
use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Infrastructure\OpenId\FacileOpenIdProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The OpenID Connect client against a provider played in memory: it publishes
 * its configuration and keys and signs ID tokens with RS256, as a real one does.
 */
final class FacileOpenIdProviderTest extends TestCase
{
    private const string ISSUER = 'https://id.example.com';
    private const string REDIRECT = 'https://foresi.example.com/login/provider/callback';

    /** @var array<string, mixed> */
    private array $configuration;
    /** @var array<string, mixed> */
    private array $claims;
    private string $key;
    private string $signingKey;
    private ?string $idToken = null;
    /** @var list<array{method: string, url: string, body: string, headers: list<string>}> */
    private array $requests = [];
    private bool $down = false;
    private SignInProvider $provider;
    private AuthorizationAttempt $attempt;

    protected function setUp(): void
    {
        $this->key = $this->privateKey();
        $this->signingKey = $this->key;
        $this->configuration = [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER.'/authorize',
            'token_endpoint' => self::ISSUER.'/token',
            'jwks_uri' => self::ISSUER.'/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
        $this->provider = new SignInProvider('Okta', SignInProviderKind::Oidc, self::ISSUER, self::ISSUER, 'client-1', 'sealed', new \DateTimeImmutable());
        $this->attempt = AuthorizationAttempt::start($this->provider->id(), AttemptPurpose::SignIn, null, new \DateTimeImmutable());
        $this->claims = [
            'iss' => self::ISSUER,
            'sub' => 'subject-1',
            'aud' => 'client-1',
            'iat' => time(),
            'exp' => time() + 300,
            'nonce' => $this->attempt->nonce,
            'email' => 'person@example.com',
        ];
    }

    public function testTheIssuerComesFromTheConfiguration(): void
    {
        self::assertSame(self::ISSUER, $this->client()->issuerAt(self::ISSUER));
        self::assertSame(self::ISSUER.'/.well-known/openid-configuration', $this->requests[0]['url']);
    }

    public function testTheAuthorizationAsksForACodeWithPkce(): void
    {
        $url = $this->client()->authorizationUrl($this->provider, $this->attempt, self::REDIRECT);

        self::assertStringStartsWith(self::ISSUER.'/authorize?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('code', $query['response_type']);
        self::assertSame('openid email profile', $query['scope']);
        self::assertSame('client-1', $query['client_id']);
        self::assertSame(self::REDIRECT, $query['redirect_uri']);
        self::assertSame($this->attempt->state, $query['state']);
        self::assertSame($this->attempt->nonce, $query['nonce']);
        self::assertSame($this->attempt->codeChallenge(), $query['code_challenge']);
        self::assertSame('S256', $query['code_challenge_method']);
    }

    public function testACodeIsExchangedForTheIdentityTheTokenNames(): void
    {
        $this->claims['tid'] = 'tenant-1';

        $identity = $this->client()->identity($this->provider, 'secret-1', $this->attempt, self::REDIRECT, ['code' => 'code-1', 'state' => $this->attempt->state]);

        self::assertSame(self::ISSUER, $identity->issuer);
        self::assertSame('subject-1', $identity->subject);
        self::assertSame('tenant-1', $identity->tenantId);
        self::assertSame('person@example.com', $identity->email);
        self::assertNull($identity->name);
        self::assertSame([], $identity->methods);
        $token = array_values(array_filter($this->requests, static fn (array $request): bool => self::ISSUER.'/token' === $request['url']))[0];
        self::assertSame('POST', $token['method']);
        parse_str($token['body'], $form);
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame('code-1', $form['code']);
        self::assertSame(self::REDIRECT, $form['redirect_uri']);
        self::assertSame($this->attempt->codeVerifier, $form['code_verifier']);
        self::assertContains('Authorization: Basic '.base64_encode('client-1:secret-1'), $token['headers']);
    }

    public function testTheNameAndTheMethodsOfTheSignInAreRead(): void
    {
        $this->claims['name'] = 'Example Person';
        $this->claims['amr'] = ['pwd', 7, 'mfa'];

        $identity = $this->identity();

        self::assertSame('Example Person', $identity->name);
        self::assertSame(['pwd', 'mfa'], $identity->methods, 'Only the methods that are strings.');
        self::assertTrue($identity->usedMultiFactor());

        $this->claims['amr'] = 'mfa';
        self::assertSame([], $this->identity()->methods, 'amr is a list (RFC 8176).');
    }

    public function testAnAnswerMustComeFromTheIssuerThatNamesItself(): void
    {
        self::assertSame('subject-1', $this->identity(['iss' => self::ISSUER])->subject);
        self::assertSame(ProviderRefused::FAILED, $this->refused(['iss' => 'https://other.example.com'])->reason());

        $this->configuration['authorization_response_iss_parameter_supported'] = true;
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
        self::assertSame('subject-1', $this->identity(['iss' => self::ISSUER])->subject);
    }

    public function testWithoutACodeNothingIsExchanged(): void
    {
        self::assertSame(ProviderRefused::FAILED, $this->refused(['code' => ''])->reason());
        self::assertSame([], $this->requests);
    }

    public function testTheTokenMustCarryTheNonceOfThisSignIn(): void
    {
        $this->claims['nonce'] = 'other';
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());

        unset($this->claims['nonce']);
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
    }

    public function testTheTokenMustBeIssuedToThisClient(): void
    {
        $this->claims['aud'] = 'client-2';
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());

        $this->claims['aud'] = ['client-1', 'client-2'];
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
        $this->claims['azp'] = 'client-2';
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
        $this->claims['azp'] = 'client-1';
        self::assertSame('subject-1', $this->identity()->subject);
    }

    public function testTheTokenMustNameItsIssuerAndSubject(): void
    {
        $this->claims['iss'] = 'https://other.example.com';
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());

        $this->claims['iss'] = self::ISSUER;
        $this->claims['sub'] = '';
        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $this->claims['exp'] = time() - 600;
        $this->claims['iat'] = time() - 1200;

        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
    }

    public function testATokenSignedByAnotherKeyIsRefused(): void
    {
        $this->signingKey = $this->privateKey();

        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
    }

    public function testAnUnsignedTokenIsRefused(): void
    {
        $this->idToken = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode((string) json_encode($this->claims)), '+/', '-_'), '=').'.';

        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
    }

    public function testATokenAnswerWithoutAnIdTokenIsRefused(): void
    {
        $this->idToken = '';

        self::assertSame(ProviderRefused::FAILED, $this->refused()->reason());
    }

    public function testEveryEndpointMustBeHttps(): void
    {
        $this->configuration['token_endpoint'] = 'http://id.example.com/token';

        self::assertSame(ProviderRefused::UNREACHABLE, $this->unreachable(fn (): string => $this->client()->issuerAt(self::ISSUER))->reason());
    }

    public function testAProviderThatCannotBeReachedIsSaidSo(): void
    {
        $this->down = true;

        self::assertSame(ProviderRefused::UNREACHABLE, $this->unreachable(fn (): string => $this->client()->issuerAt(self::ISSUER))->reason());
        self::assertSame(ProviderRefused::UNREACHABLE, $this->unreachable(fn (): string => $this->client()->authorizationUrl($this->provider, $this->attempt, self::REDIRECT))->reason());
    }

    public function testAPrivateAddressIsNotReachedUnlessAllowed(): void
    {
        self::assertSame(ProviderRefused::UNREACHABLE, $this->unreachable(fn (): string => $this->client(allowPrivateHosts: false)->issuerAt('https://127.0.0.1'))->reason());
        self::assertSame([], $this->requests);
    }

    /**
     * @param array<string, string> $response
     */
    private function identity(array $response = []): \Foresi\Identity\Application\Provider\ProviderIdentity
    {
        return $this->client()->identity($this->provider, 'secret-1', $this->attempt, self::REDIRECT, $response + ['code' => 'code-1', 'state' => $this->attempt->state]);
    }

    /**
     * @param array<string, string> $response
     */
    private function refused(array $response = []): ProviderRefused
    {
        return $this->unreachable(fn (): \Foresi\Identity\Application\Provider\ProviderIdentity => $this->identity($response));
    }

    private function unreachable(\Closure $call): ProviderRefused
    {
        try {
            $call();
        } catch (ProviderRefused $refused) {
            return $refused;
        }
        self::fail('Nothing was refused.');
    }

    private function client(bool $allowPrivateHosts = true): FacileOpenIdProvider
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => \is_string($options['body'] ?? null) ? $options['body'] : '', 'headers' => array_values(array_filter($headers, \is_string(...)))];
            if ($this->down) {
                return new MockResponse('', ['http_code' => 503]);
            }

            return match (parse_url($url, \PHP_URL_PATH)) {
                '/.well-known/openid-configuration' => new MockResponse((string) json_encode($this->configuration), ['response_headers' => ['content-type' => 'application/json']]),
                '/jwks' => new MockResponse((string) json_encode(['keys' => [$this->publicJwk($this->key)]]), ['response_headers' => ['content-type' => 'application/json']]),
                '/token' => new MockResponse((string) json_encode(array_filter(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 300, 'id_token' => $this->idToken ?? JWT::encode($this->claims, $this->signingKey, 'RS256', 'key-1')], static fn (mixed $value): bool => '' !== $value)), ['response_headers' => ['content-type' => 'application/json']]),
                default => new MockResponse('', ['http_code' => 404]),
            };
        });

        return new FacileOpenIdProvider($http, new ArrayAdapter(), $allowPrivateHosts);
    }

    private function privateKey(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        self::assertIsString($pem);

        return $pem;
    }

    /**
     * @return array<string, string>
     */
    private function publicJwk(string $privatePem): array
    {
        $key = openssl_pkey_get_private($privatePem);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsArray($details['rsa']);
        [$n, $e] = [$details['rsa']['n'], $details['rsa']['e']];
        self::assertIsString($n);
        self::assertIsString($e);
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['kty' => 'RSA', 'kid' => 'key-1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $encode($n), 'e' => $encode($e)];
    }
}

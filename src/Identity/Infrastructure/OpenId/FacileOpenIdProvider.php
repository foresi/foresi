<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\OpenId;

use Facile\JoseVerifier\JWK\JwksProviderBuilder;
use Facile\OpenIDClient\AuthMethod\AuthMethodFactory;
use Facile\OpenIDClient\AuthMethod\ClientSecretBasic;
use Facile\OpenIDClient\Client\ClientBuilder;
use Facile\OpenIDClient\Client\ClientInterface;
use Facile\OpenIDClient\Client\Metadata\ClientMetadata;
use Facile\OpenIDClient\Issuer\IssuerBuilder;
use Facile\OpenIDClient\Issuer\IssuerInterface;
use Facile\OpenIDClient\Issuer\Metadata\Provider\MetadataProviderBuilder;
use Facile\OpenIDClient\Service\AuthorizationService;
use Facile\OpenIDClient\Service\Builder\AuthorizationServiceBuilder;
use Facile\OpenIDClient\Token\IdTokenVerifierBuilder;
use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use Foresi\Identity\Application\Provider\OpenIdProvider;
use Foresi\Identity\Application\Provider\ProviderIdentity;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Domain\SignInProvider;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Foresi as an OpenID Connect client on facile-it/php-openid-client (ADR
 * 0060): the provider's configuration by OpenID Connect Discovery, the code
 * flow with PKCE, and the ID token checked for its signature by the provider's
 * published keys, its issuer, audience, expiry and nonce. The library leaves
 * two checks to its caller, which are made here: the issuer of the
 * authorization response (RFC 9207) and, when the token names several
 * audiences, that it was issued to this client (azp).
 *
 * The client authenticates with client_secret_basic only; the library's other
 * methods are not loaded. Every request goes out without redirects, within a
 * few seconds, and never to a private address unless the installation allows it
 * (app.sign_in_providers.allow_private_hosts), so a provider's address cannot
 * reach inside the network. The configuration and the keys are cached for an
 * hour; a token signed by a key not yet cached reloads the keys once.
 */
final readonly class FacileOpenIdProvider implements OpenIdProvider
{
    public const string SCOPE = 'openid email profile';
    public const float TIMEOUT_SECONDS = 5.0;
    public const int CACHE_SECONDS = 3600;

    private Psr18Client $http;
    private CacheInterface $cache;

    public function __construct(
        HttpClientInterface $httpClient,
        #[Autowire(service: 'cache.app')] CacheItemPoolInterface $cache,
        #[Autowire(param: 'app.sign_in_providers.allow_private_hosts')] bool $allowPrivateHosts = false,
    ) {
        $client = $httpClient->withOptions(['max_redirects' => 0, 'timeout' => self::TIMEOUT_SECONDS, 'max_duration' => 2 * self::TIMEOUT_SECONDS]);
        $this->http = new Psr18Client($allowPrivateHosts ? $client : new NoPrivateNetworkHttpClient($client));
        $this->cache = new Psr16Cache($cache);
    }

    public function issuerAt(string $discoveryUrl): string
    {
        return $this->issuer($discoveryUrl, cached: false)->getMetadata()->getIssuer();
    }

    public function authorizationUrl(SignInProvider $provider, AuthorizationAttempt $attempt, string $redirectUri): string
    {
        $client = $this->client($provider, '', $redirectUri);
        try {
            return $this->service()->getAuthorizationUri($client, [
                'response_type' => 'code',
                'scope' => self::SCOPE,
                'redirect_uri' => $redirectUri,
                'state' => $attempt->state,
                'nonce' => $attempt->nonce,
                'code_challenge' => $attempt->codeChallenge(),
                'code_challenge_method' => 'S256',
            ]);
        } catch (\Exception $failure) {
            throw ProviderRefused::unreachable($failure->getMessage());
        }
    }

    public function identity(SignInProvider $provider, #[\SensitiveParameter] string $clientSecret, AuthorizationAttempt $attempt, string $redirectUri, array $response): ProviderIdentity
    {
        $code = $response['code'] ?? '';
        if ('' === $code) {
            throw ProviderRefused::failed('The provider sent no code.');
        }
        $client = $this->client($provider, $clientSecret, $redirectUri);
        $metadata = $client->getIssuer()->getMetadata();
        // RFC 9207: a provider that names itself in its answers must have named itself.
        $named = $response['iss'] ?? null;
        if ((null !== $named && $named !== $metadata->getIssuer()) || (null === $named && true === ($metadata->toArray()['authorization_response_iss_parameter_supported'] ?? false))) {
            throw ProviderRefused::failed('The answer came from another issuer.');
        }
        try {
            $tokens = $this->service()->grant($client, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'code_verifier' => $attempt->codeVerifier,
            ]);
            $idToken = $tokens->getIdToken();
            if (null === $idToken) {
                throw ProviderRefused::failed('The provider sent no ID token.');
            }
            $claims = new IdTokenVerifierBuilder()->build($client)->withNonce($attempt->nonce)->verify($idToken);
        } catch (ProviderRefused $refused) {
            throw $refused;
        } catch (\Exception $failure) {
            throw ProviderRefused::failed('The code was not exchanged or the ID token did not verify: '.$failure->getMessage());
        }

        return $this->identityOf($claims, $attempt, $provider->clientId());
    }

    /**
     * @param array<string, mixed> $claims the verified claims of the ID token
     *
     * @throws ProviderRefused
     */
    private function identityOf(array $claims, AuthorizationAttempt $attempt, string $clientId): ProviderIdentity
    {
        $string = static fn (string $claim): ?string => isset($claims[$claim]) && \is_string($claims[$claim]) && '' !== $claims[$claim] ? $claims[$claim] : null;
        $issuer = $string('iss');
        $subject = $string('sub');
        if (null === $issuer || null === $subject) {
            throw ProviderRefused::failed('The provider sent no ID token, or one without its issuer and subject.');
        }
        // The library checks a nonce only when the token has one; this flow always asks for one.
        if (!hash_equals($attempt->nonce, $string('nonce') ?? '')) {
            throw ProviderRefused::failed('The ID token does not carry the nonce of this sign-in.');
        }
        $audiences = \is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        if (\count($audiences) > 1 && $string('azp') !== $clientId) {
            throw ProviderRefused::failed('The ID token was issued to another client.');
        }

        $methods = \is_array($claims['amr'] ?? null) ? array_values(array_filter($claims['amr'], \is_string(...))) : [];

        return new ProviderIdentity($issuer, $subject, $string('tid'), $string('email'), $string('name'), $methods);
    }

    /**
     * @throws ProviderRefused
     */
    private function client(SignInProvider $provider, #[\SensitiveParameter] string $clientSecret, string $redirectUri): ClientInterface
    {
        $clientId = $provider->clientId();
        if ('' === $clientId || '' === $redirectUri) {
            throw ProviderRefused::failed('A client needs its ID and redirect URI.');
        }
        $metadata = ['client_id' => $clientId, 'token_endpoint_auth_method' => 'client_secret_basic', 'redirect_uris' => [$redirectUri]];
        if ('' !== $clientSecret) {
            $metadata['client_secret'] = $clientSecret;
        }

        return new ClientBuilder()
            ->setIssuer($this->issuer($provider->discoveryUrl(), cached: true))
            ->setClientMetadata(ClientMetadata::fromArray($metadata))
            ->setAuthMethodFactory(new AuthMethodFactory([new ClientSecretBasic()]))
            ->setHttpClient($this->http)
            ->build();
    }

    /**
     * @throws ProviderRefused
     */
    private function issuer(string $discoveryUrl, bool $cached): IssuerInterface
    {
        $metadata = new MetadataProviderBuilder()->setClient($this->http)->setHttpClient($this->http);
        $keys = new JwksProviderBuilder()->withHttpClient($this->http);
        if ($cached) {
            $metadata = $metadata->setCache($this->cache)->setCacheTtl(self::CACHE_SECONDS);
            $keys = $keys->withCache($this->cache)->withCacheTtl(self::CACHE_SECONDS);
        }
        try {
            $issuer = new IssuerBuilder()->setMetadataProviderBuilder($metadata)->setJwksProviderBuilder($keys)->build($discoveryUrl);
            $endpoints = [$issuer->getMetadata()->getAuthorizationEndpoint(), $issuer->getMetadata()->getTokenEndpoint() ?? '', $issuer->getMetadata()->getJwksUri()];
        } catch (\Exception $failure) {
            throw ProviderRefused::unreachable($failure instanceof \LogicException || $failure instanceof \RuntimeException ? $failure->getMessage() : 'it could not be reached');
        }
        foreach ($endpoints as $endpoint) {
            if (!str_starts_with($endpoint, 'https://')) {
                throw ProviderRefused::unreachable('it names an endpoint that is not https');
            }
        }

        return $issuer;
    }

    private function service(): AuthorizationService
    {
        $builder = new AuthorizationServiceBuilder();
        $builder->setHttpClient($this->http);

        return $builder->build();
    }
}

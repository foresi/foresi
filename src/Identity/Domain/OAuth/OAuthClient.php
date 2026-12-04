<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain\OAuth;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Domain\Id;

/**
 * A program that asks people to connect it over OAuth (ADR 0036). Its client id
 * is either the https URL of its metadata document (CIMD), whose name is
 * vouched for by that URL's host, or an id Foresi gave it at registration (DCR),
 * whose name is only what it said. No client ever holds a secret: a public
 * client proves itself with PKCE alone, and a client described by a metadata
 * document may also sign a JWT with a key it publishes (private_key_jwt).
 */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_client')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_client_client_id', columns: ['client_id'])]
class OAuthClient
{
    public const int NAME_MAX_LENGTH = 80;
    public const int CLIENT_ID_MAX_LENGTH = 2048;
    public const int MAX_REDIRECT_URIS = 10;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'string', length: self::NAME_MAX_LENGTH)]
    private string $name;

    /** @var list<string> */
    #[ORM\Column(name: 'redirect_uris', type: 'json', options: ['jsonb' => true])]
    private array $redirectUris;

    #[ORM\Column(name: 'described_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $describedAt;

    #[ORM\Column(name: 'token_endpoint_auth_method', type: 'string', length: 16, enumType: ClientAuthMethod::class, options: ['default' => 'none'])]
    private ClientAuthMethod $authMethod = ClientAuthMethod::None;

    /** The algorithm its assertions must be signed with, when its metadata names one. */
    #[ORM\Column(name: 'signing_alg', type: 'string', length: 10, nullable: true)]
    private ?string $signingAlg = null;

    #[ORM\Column(name: 'jwks_uri', type: 'string', length: self::CLIENT_ID_MAX_LENGTH, nullable: true)]
    private ?string $jwksUri = null;

    /**
     * Its public keys: as its metadata gave them, or as last read from the jwks_uri.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    private ?array $jwks = null;

    #[ORM\Column(name: 'jwks_read_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $jwksReadAt = null;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        #[ORM\Column(name: 'client_id', type: 'string', length: self::CLIENT_ID_MAX_LENGTH)]
        private string $clientId,
        #[ORM\Column(type: 'string', length: 8, enumType: OAuthClientKind::class)]
        private OAuthClientKind $kind,
        string $name,
        array $redirectUris,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $createdAt,
    ) {
        if ('' === $clientId || \strlen($clientId) > self::CLIENT_ID_MAX_LENGTH) {
            throw new \InvalidArgumentException('An OAuth client has a client id.');
        }
        $this->id = Id::generate();
        $this->describe($name, $redirectUris, $createdAt);
    }

    /**
     * What the client says about itself: from its metadata document, read again
     * when the copy is old, or from its registration.
     *
     * @param list<string> $redirectUris
     */
    public function describe(string $name, array $redirectUris, \DateTimeImmutable $now): void
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ('' === $name) {
            throw new \InvalidArgumentException('An OAuth client has a name.');
        }
        if ([] === $redirectUris || \count($redirectUris) > self::MAX_REDIRECT_URIS) {
            throw new \InvalidArgumentException(\sprintf('An OAuth client has 1 to %d redirect URIs.', self::MAX_REDIRECT_URIS));
        }
        foreach ($redirectUris as $uri) {
            if (!RedirectUri::isAllowed($uri)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not an allowed redirect URI.', $uri));
            }
        }
        $this->name = mb_substr($name, 0, self::NAME_MAX_LENGTH);
        $this->redirectUris = array_values(array_unique($redirectUris));
        $this->describedAt = $now;
    }

    /**
     * How it proves itself at the token endpoint, from its metadata document.
     * A private_key_jwt client has its keys at a jwks_uri, read when needed,
     * or in its metadata (jwks); a public client has none.
     *
     * @param array<string, mixed>|null $jwks
     */
    public function authenticateWith(ClientAuthMethod $method, ?string $signingAlg, ?string $jwksUri, ?array $jwks, \DateTimeImmutable $now): void
    {
        if (ClientAuthMethod::None === $method) {
            $signingAlg = $jwksUri = $jwks = null;
        } elseif ((null === $jwksUri) === (null === $jwks)) {
            throw new \InvalidArgumentException('A private_key_jwt client has either a jwks_uri or a jwks.');
        }
        if (null !== $jwksUri && \strlen($jwksUri) > self::CLIENT_ID_MAX_LENGTH) {
            throw new \InvalidArgumentException('The jwks_uri is too long.');
        }
        $keysMoved = $jwksUri !== $this->jwksUri;
        $this->authMethod = $method;
        $this->signingAlg = $signingAlg;
        $this->jwksUri = $jwksUri;
        if (null !== $jwks) {
            $this->jwks = $jwks;
            $this->jwksReadAt = $now;
        } elseif ($keysMoved) {
            $this->jwks = null;
            $this->jwksReadAt = null;
        }
    }

    /**
     * The keys as just read from its jwks_uri.
     *
     * @param array<string, mixed> $jwks
     */
    public function keysRead(array $jwks, \DateTimeImmutable $now): void
    {
        if (null === $this->jwksUri) {
            throw new \LogicException('Only the keys of a jwks_uri are read again.');
        }
        $this->jwks = $jwks;
        $this->jwksReadAt = $now;
    }

    public function authMethod(): ClientAuthMethod
    {
        return $this->authMethod;
    }

    public function signingAlg(): ?string
    {
        return $this->signingAlg;
    }

    public function jwksUri(): ?string
    {
        return $this->jwksUri;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function jwks(): ?array
    {
        return $this->jwks;
    }

    public function jwksReadAt(): ?\DateTimeImmutable
    {
        return $this->jwksReadAt;
    }

    public function allowsRedirect(string $uri): bool
    {
        return array_any($this->redirectUris, static fn (string $registered): bool => RedirectUri::matches($registered, $uri));
    }

    public function id(): string
    {
        return $this->id;
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function kind(): OAuthClientKind
    {
        return $this->kind;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function redirectUris(): array
    {
        return $this->redirectUris;
    }

    /**
     * The host that vouches for the name: that of the metadata document; null for a registered client.
     */
    public function verifiedHost(): ?string
    {
        if (OAuthClientKind::Metadata !== $this->kind) {
            return null;
        }
        $host = parse_url($this->clientId, \PHP_URL_HOST);

        return \is_string($host) ? $host : null;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function describedAt(): \DateTimeImmutable
    {
        return $this->describedAt;
    }
}

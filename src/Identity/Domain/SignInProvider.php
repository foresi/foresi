<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Domain\Id;

/**
 * An OpenID Connect provider people of the instance may sign in with (ADR
 * 0060), set up by an owner: Google, Microsoft Entra ID or any other. Foresi
 * is a client of the provider, registered there with the client ID and secret
 * kept here; the secret is sealed. The issuer is the one the provider's own
 * configuration names, and it is the first half of every identity linked
 * through the provider. A provider that is off shows no button and signs no one
 * in, and its links stay.
 *
 * Whether the provider's word counts for a second factor is the owner's
 * choice, off by default: on, a sign-in whose ID token says the person used
 * more than one factor there (amr) asks for no code here; off, or without
 * that, Foresi asks for its own second factor as after a password.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sign_in_provider')]
#[ORM\UniqueConstraint(name: 'uniq_sign_in_provider_issuer', columns: ['issuer'])]
class SignInProvider implements Audited
{
    public const int NAME_MAX_LENGTH = 80;
    public const int URL_MAX_LENGTH = 255;
    public const int CLIENT_ID_MAX_LENGTH = 255;
    /** The most providers an instance offers: each is a button on the sign-in page. */
    public const int MAX = 10;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    /** The name on the sign-in button, "Continue with <name>". */
    #[NotPersonalData]
    #[ORM\Column(type: 'string', length: self::NAME_MAX_LENGTH)]
    private string $name;

    #[NotPersonalData]
    #[ORM\Column(name: 'client_id', type: 'string', length: self::CLIENT_ID_MAX_LENGTH)]
    private string $clientId;

    /** The client secret, sealed (Sealer); never shown again once saved. */
    #[AuditExcluded]
    #[NotPersonalData]
    #[ORM\Column(name: 'client_secret_sealed', type: 'text')]
    private string $clientSecretSealed;

    #[ORM\Column(type: 'boolean')]
    private bool $enabled = true;

    #[ORM\Column(name: 'trusts_provider_mfa', type: 'boolean', options: ['default' => false])]
    private bool $trustsProviderMfa = false;

    /**
     * @param string $discoveryUrl where the provider's configuration is read (OpenID Connect Discovery)
     * @param string $issuer       the issuer that configuration names, which its ID tokens carry
     */
    public function __construct(
        string $name,
        #[ORM\Column(type: 'string', length: 16, enumType: SignInProviderKind::class)]
        private SignInProviderKind $kind,
        #[NotPersonalData]
        #[ORM\Column(name: 'discovery_url', type: 'string', length: self::URL_MAX_LENGTH)]
        private string $discoveryUrl,
        #[NotPersonalData]
        #[ORM\Column(type: 'string', length: self::URL_MAX_LENGTH)]
        private string $issuer,
        string $clientId,
        #[\SensitiveParameter] string $clientSecretSealed,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $createdAt,
    ) {
        self::usableIssuer($discoveryUrl);
        self::usableIssuer($issuer);
        $this->id = Id::generate();
        $this->name = self::usableName($name);
        $this->clientId = $this->usableClientId($clientId);
        $this->clientSecretSealed = $this->usableSecret($clientSecretSealed);
    }

    /**
     * @throws \InvalidArgumentException when a value is not usable
     */
    public function change(string $name, string $clientId, bool $enabled, bool $trustsProviderMfa): void
    {
        $this->name = self::usableName($name);
        $this->clientId = $this->usableClientId($clientId);
        $this->enabled = $enabled;
        $this->trustsProviderMfa = $trustsProviderMfa;
    }

    public function replaceSecret(#[\SensitiveParameter] string $clientSecretSealed): void
    {
        $this->clientSecretSealed = $this->usableSecret($clientSecretSealed);
    }

    /**
     * @throws \InvalidArgumentException when it is blank or longer than NAME_MAX_LENGTH
     */
    public static function usableName(string $name): string
    {
        $name = trim($name);
        if ('' === $name) {
            throw new \InvalidArgumentException('A sign-in provider needs a name.');
        }
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A sign-in provider name has at most %d characters.', self::NAME_MAX_LENGTH));
        }

        return $name;
    }

    /**
     * An issuer is an https URL without a query or fragment (OpenID Connect Discovery 1.0, 2).
     *
     * @throws \InvalidArgumentException
     */
    public static function usableIssuer(string $issuer): string
    {
        $issuer = rtrim(trim($issuer), '/');
        $parts = parse_url($issuer);
        if (\strlen($issuer) > self::URL_MAX_LENGTH || !\is_array($parts) || 'https' !== ($parts['scheme'] ?? null) || '' === ($parts['host'] ?? '')
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('An issuer is an https address without a query.');
        }

        return $issuer;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function usableClientId(string $clientId): string
    {
        $clientId = trim($clientId);
        if ('' === $clientId || \strlen($clientId) > self::CLIENT_ID_MAX_LENGTH) {
            throw new \InvalidArgumentException('A client ID has 1 to 255 characters.');
        }

        return $clientId;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function usableSecret(#[\SensitiveParameter] string $sealed): string
    {
        if ('' === $sealed) {
            throw new \InvalidArgumentException('A sign-in provider needs its client secret.');
        }

        return $sealed;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function kind(): SignInProviderKind
    {
        return $this->kind;
    }

    public function discoveryUrl(): string
    {
        return $this->discoveryUrl;
    }

    public function issuer(): string
    {
        return $this->issuer;
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function clientSecretSealed(): string
    {
        return $this->clientSecretSealed;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Whether a sign-in the provider says took more than one factor needs no second factor here.
     */
    public function trustsProviderMfa(): bool
    {
        return $this->trustsProviderMfa;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}

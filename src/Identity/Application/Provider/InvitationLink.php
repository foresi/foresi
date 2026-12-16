<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

/**
 * An account at a provider that vouched for an invited person, kept in their
 * session while they choose a password: accepting the invitation links it to
 * the new account. It names the invitation it came for and lasts LIFETIME from
 * the provider's answer.
 */
final readonly class InvitationLink
{
    public const string LIFETIME = 'PT10M';

    public function __construct(
        public string $invitationToken,
        public string $providerId,
        public string $providerName,
        public ProviderIdentity $identity,
        public \DateTimeImmutable $verifiedAt,
    ) {
    }

    /**
     * Whether the link is for this invitation and still fresh.
     */
    public function isFor(string $invitationToken, \DateTimeImmutable $now): bool
    {
        return hash_equals($this->invitationToken, $invitationToken) && !$this->hasExpired($now);
    }

    public function hasExpired(\DateTimeImmutable $now): bool
    {
        return $now > $this->verifiedAt->add(new \DateInterval(self::LIFETIME));
    }

    /**
     * The link as the session keeps it, or null when what the session holds is not one.
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (!\is_array($stored)) {
            return null;
        }
        foreach (['invitation', 'provider', 'provider_name', 'issuer', 'subject', 'verified'] as $key) {
            if (!\is_string($stored[$key] ?? null) || '' === $stored[$key]) {
                return null;
            }
        }
        $optional = [];
        foreach (['tenant', 'email', 'name'] as $key) {
            $value = $stored[$key] ?? null;
            if (null !== $value && !\is_string($value)) {
                return null;
            }
            $optional[$key] = $value;
        }
        $methods = $stored['methods'] ?? null;
        $verifiedAt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $stored['verified']);
        if (!\is_array($methods) || !array_is_list($methods) || array_filter($methods, \is_string(...)) !== $methods
            || !$verifiedAt instanceof \DateTimeImmutable) {
            return null;
        }
        /** @var list<string> $methods */
        $identity = new ProviderIdentity($stored['issuer'], $stored['subject'], $optional['tenant'], $optional['email'], $optional['name'], $methods);

        return new self($stored['invitation'], $stored['provider'], $stored['provider_name'], $identity, $verifiedAt);
    }

    /**
     * @return array{invitation: string, provider: string, provider_name: string, issuer: string, subject: string, tenant: ?string, email: ?string, name: ?string, methods: list<string>, verified: string}
     */
    public function toArray(): array
    {
        return [
            'invitation' => $this->invitationToken,
            'provider' => $this->providerId,
            'provider_name' => $this->providerName,
            'issuer' => $this->identity->issuer,
            'subject' => $this->identity->subject,
            'tenant' => $this->identity->tenantId,
            'email' => $this->identity->email,
            'name' => $this->identity->name,
            'methods' => $this->identity->methods,
            'verified' => $this->verifiedAt->format(\DATE_ATOM),
        ];
    }
}

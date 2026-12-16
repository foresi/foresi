<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

/**
 * One trip to a provider and back (ADR 0060), kept in the person's session
 * until the provider answers, at most LIFETIME, and used once. The state ties
 * the answer to this session (RFC 6749, 10.12), the nonce ties the ID token to
 * this trip (OpenID Connect Core 1.0, 3.1.2.1) and the verifier proves that
 * whoever exchanges the code started the trip (PKCE, RFC 7636, S256).
 */
final readonly class AuthorizationAttempt
{
    public const string LIFETIME = 'PT10M';

    private function __construct(
        public string $providerId,
        public AttemptPurpose $purpose,
        /** The signed-in person who links an account; null for a sign-in. */
        public ?string $userId,
        public string $state,
        public string $nonce,
        public string $codeVerifier,
        public \DateTimeImmutable $startedAt,
        /** The token of the invitation being accepted; null unless that is the purpose. */
        public ?string $invitationToken = null,
    ) {
    }

    public static function start(string $providerId, AttemptPurpose $purpose, ?string $userId, \DateTimeImmutable $now, ?string $invitationToken = null): self
    {
        if (!self::consistent($purpose, $userId, $invitationToken)) {
            throw new \InvalidArgumentException('Only a link names the person who makes it, and only an invitation its token.');
        }

        return new self($providerId, $purpose, $userId, self::random(), self::random(), self::random(), $now, $invitationToken);
    }

    /**
     * The attempt as the session keeps it, or null when what the session holds is not one.
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (!\is_array($stored)) {
            return null;
        }
        $purpose = AttemptPurpose::tryFrom(\is_string($stored['purpose'] ?? null) ? $stored['purpose'] : '');
        $strings = ['provider', 'state', 'nonce', 'verifier', 'started'];
        foreach ($strings as $key) {
            if (!\is_string($stored[$key] ?? null) || '' === $stored[$key]) {
                return null;
            }
        }
        $userId = $stored['user'] ?? null;
        $invitation = $stored['invitation'] ?? null;
        $startedAt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $stored['started']);
        if (null === $purpose || (null !== $userId && !\is_string($userId)) || (null !== $invitation && !\is_string($invitation))
            || !$startedAt instanceof \DateTimeImmutable || !self::consistent($purpose, $userId, $invitation)) {
            return null;
        }

        return new self($stored['provider'], $purpose, $userId, $stored['state'], $stored['nonce'], $stored['verifier'], $startedAt, $invitation);
    }

    /**
     * @return array{provider: string, purpose: string, user: ?string, invitation: ?string, state: string, nonce: string, verifier: string, started: string}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->providerId,
            'purpose' => $this->purpose->value,
            'user' => $this->userId,
            'invitation' => $this->invitationToken,
            'state' => $this->state,
            'nonce' => $this->nonce,
            'verifier' => $this->codeVerifier,
            'started' => $this->startedAt->format(\DATE_ATOM),
        ];
    }

    /**
     * The PKCE challenge of the verifier, S256.
     */
    public function codeChallenge(): string
    {
        return self::base64Url(hash('sha256', $this->codeVerifier, true));
    }

    public function hasExpired(\DateTimeImmutable $now): bool
    {
        return $now > $this->startedAt->add(new \DateInterval(self::LIFETIME));
    }

    /**
     * Whether the state the provider sent back is this attempt's.
     */
    public function answers(string $state): bool
    {
        return hash_equals($this->state, $state);
    }

    private static function consistent(AttemptPurpose $purpose, ?string $userId, ?string $invitationToken): bool
    {
        return \in_array($purpose, [AttemptPurpose::Link, AttemptPurpose::Confirm], true) === (null !== $userId)
            && (AttemptPurpose::Invitation === $purpose) === (null !== $invitationToken && '' !== $invitationToken);
    }

    private static function random(): string
    {
        return self::base64Url(random_bytes(32));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

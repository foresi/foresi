<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\SignInProvider;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why a sign-in provider was not set up or changed, or why a trip to one did
 * not sign anyone in or link anything (ADR 0060). The reason is the key of the
 * message (providers.error.<reason>); the field, when there is one, is the form
 * field it belongs to.
 */
final class ProviderRefused extends \DomainException implements Refused
{
    public const string NAME_FIELD = 'name';
    public const string ISSUER_FIELD = 'issuer';
    public const string CLIENT_ID_FIELD = 'client_id';
    public const string SECRET_FIELD = 'client_secret';

    public const string NAME = 'name';
    public const string ISSUER = 'issuer';
    public const string CLIENT_ID = 'client_id';
    public const string SECRET = 'client_secret';
    public const string UNREACHABLE = 'unreachable';
    public const string ISSUER_TAKEN = 'issuer_taken';
    public const string TOO_MANY = 'too_many';
    public const string SEALING_UNAVAILABLE = 'sealing_unavailable';
    public const string NOT_OWNER = 'not_owner';
    public const string NOT_FOUND = 'not_found';
    public const string EXPIRED = 'expired';
    public const string CANCELLED = 'cancelled';
    public const string FAILED = 'failed';
    public const string NOT_LINKED = 'not_linked';
    public const string LINKED_ELSEWHERE = 'linked_elsewhere';
    public const string ALREADY_LINKED = 'already_linked';
    /** The link is the last way in of a person without a password. */
    public const string LAST_WAY_IN = 'last_way_in';
    /** The provider is the only way in of the people the refusal names. */
    public const string ONLY_WAY_IN = 'only_way_in';

    /**
     * @param array<string, scalar|list<scalar>|null> $details
     */
    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message, private readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $field, string $message): self
    {
        return new self($field, RefusalKind::Invalid, $field, $message);
    }

    public static function unreachable(string $why): self
    {
        return new self(self::UNREACHABLE, RefusalKind::Invalid, self::ISSUER_FIELD, \sprintf('The provider\'s configuration could not be read: %s.', $why));
    }

    public static function issuerTaken(): self
    {
        return new self(self::ISSUER_TAKEN, RefusalKind::Invalid, self::ISSUER_FIELD, 'A sign-in provider with this issuer is set up already.');
    }

    public static function tooMany(): self
    {
        return new self(self::TOO_MANY, RefusalKind::Invalid, null, \sprintf('An instance has at most %d sign-in providers.', SignInProvider::MAX));
    }

    public static function sealingUnavailable(): self
    {
        return new self(self::SEALING_UNAVAILABLE, RefusalKind::Invalid, null, 'No key is configured to seal the client secret.');
    }

    public static function notOwner(): self
    {
        return new self(self::NOT_OWNER, RefusalKind::Forbidden, null, 'Only an owner sets up sign-in providers.');
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, RefusalKind::NotFound, null, 'There is no such sign-in provider or linked account.');
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED, RefusalKind::Invalid, null, 'The provider did not answer in time, or the answer was used already; start again.');
    }

    public static function cancelled(): self
    {
        return new self(self::CANCELLED, RefusalKind::Invalid, null, 'The sign-in at the provider was cancelled.');
    }

    public static function failed(string $why): self
    {
        return new self(self::FAILED, RefusalKind::Invalid, null, $why);
    }

    public static function notLinked(): self
    {
        return new self(self::NOT_LINKED, RefusalKind::Invalid, null, 'This account at the provider is linked to no one here.');
    }

    public static function linkedElsewhere(): self
    {
        return new self(self::LINKED_ELSEWHERE, RefusalKind::Invalid, null, 'This account at the provider is linked to someone else.');
    }

    public static function alreadyLinked(): self
    {
        return new self(self::ALREADY_LINKED, RefusalKind::Invalid, null, 'An account at this provider is linked already.');
    }

    public static function lastWayIn(): self
    {
        return new self(self::LAST_WAY_IN, RefusalKind::Conflict, null, 'This is the last way the person signs in: they have no password and no other linked account or passkey. Set a password first.');
    }

    /**
     * @param list<array{id: string, name: string, email: string}> $people
     */
    public static function onlyWayIn(array $people): self
    {
        return new self(self::ONLY_WAY_IN, RefusalKind::Conflict, null, \sprintf('%d people sign in only through this provider, so it cannot be removed: turn it off instead, and they set a first password with "Forgot password".', \count($people)), ['affected_people_ids' => array_column($people, 'id')]);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function kind(): RefusalKind
    {
        return $this->kind;
    }

    public function field(): ?string
    {
        return $this->field;
    }

    public function details(): array
    {
        return $this->details;
    }
}

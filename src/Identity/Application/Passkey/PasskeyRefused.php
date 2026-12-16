<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why a passkey was not added, renamed, removed or let in. A failed sign-in
 * says no more than that it failed, so it tells no one which passkeys exist.
 */
final class PasskeyRefused extends \DomainException implements Refused
{
    public const string NAME_FIELD = 'name';
    public const string NAME_BLANK = 'name_blank';
    public const string NAME_TOO_LONG = 'name_too_long';
    public const string TOO_MANY = 'too_many';
    public const string NOT_VERIFIED = 'not_verified';
    public const string EXPIRED = 'expired';
    public const string ALREADY_ADDED = 'already_added';
    public const string SIGN_IN_FAILED = 'sign_in_failed';
    public const string NOT_FOUND = 'not_found';
    /** The passkey is the last way in of a person without a password. */
    public const string LAST_WAY_IN = 'last_way_in';

    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function name(string $reason, string $message): self
    {
        return new self($reason, RefusalKind::Invalid, self::NAME_FIELD, $message);
    }

    public static function tooMany(): self
    {
        return new self(self::TOO_MANY, RefusalKind::Invalid, null, 'A person has at most 10 passkeys.');
    }

    public static function notVerified(string $message): self
    {
        return new self(self::NOT_VERIFIED, RefusalKind::Invalid, null, $message);
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED, RefusalKind::Invalid, null, 'The passkey was not used in time; start again.');
    }

    public static function alreadyAdded(): self
    {
        return new self(self::ALREADY_ADDED, RefusalKind::Invalid, null, 'This passkey is added already.');
    }

    public static function signInFailed(): self
    {
        return new self(self::SIGN_IN_FAILED, RefusalKind::Invalid, null, 'The passkey did not sign anyone in.');
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, RefusalKind::NotFound, null, 'The person has no such passkey.');
    }

    public static function lastWayIn(): self
    {
        return new self(self::LAST_WAY_IN, RefusalKind::Conflict, null, 'This is the last way the person signs in: they have no password and no linked account or other passkey. Set a password first.');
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
        return [];
    }
}

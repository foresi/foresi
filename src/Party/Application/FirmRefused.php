<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * What setting up or changing the firm refuses (ADR 0032), alike on the firm
 * settings page and over the API: a stable reason, the input field it is about
 * and the kind that decides the status.
 */
final class FirmRefused extends \DomainException implements Refused
{
    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function invalid(string $reason, string $field, string $message): self
    {
        return new self($reason, RefusalKind::Invalid, $field, $message);
    }

    public static function conflict(string $reason, string $message): self
    {
        return new self($reason, RefusalKind::Conflict, null, $message);
    }

    public static function exists(): self
    {
        return self::conflict('firm_exists', 'The instance has its firm already, and it holds one (ADR 0039). Change it with PATCH /api/v1/firm.');
    }

    public static function notSetUp(): self
    {
        return new self('not_found', RefusalKind::NotFound, null, 'The instance has no firm yet: set it up with POST /api/v1/firm.');
    }

    /**
     * The firm is the organisation's identity on every document: a member, a
     * guest and anyone signed out are refused alike, as on the firm settings page.
     */
    public static function ownerOnly(): self
    {
        return new self('owner_only', RefusalKind::Forbidden, null, 'Only the owner of the organisation sets up and changes the firm.');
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

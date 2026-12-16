<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * A movement was not marked or unmarked, and nothing was stored (ADR 0032): a
 * stable reason, the input field it is about and the kind that decides the
 * status. The screen translates the reason.
 */
final class MovementRefused extends \DomainException implements Refused
{
    /** The movement is paired, a possible duplicate, marked already, or its message failed its checks. */
    public const string NOT_MARKABLE = 'not_markable';
    /** The movement carries no mark to take back. */
    public const string NOT_MARKED = 'not_marked';

    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function notMarkable(): self
    {
        return new self(self::NOT_MARKABLE, RefusalKind::Conflict, null, 'Only an unmatched movement, or an outgoing one recorded only, is marked; unpair a paired one first.');
    }

    public static function notMarked(): self
    {
        return new self(self::NOT_MARKED, RefusalKind::Conflict, null, 'The movement is neither the owner\'s money nor an own transfer.');
    }

    public static function notFound(): self
    {
        return new self('not_found', RefusalKind::NotFound, null, 'The organisation has no such bank movement.');
    }

    public static function invalid(string $reason, string $field, string $message): self
    {
        return new self($reason, RefusalKind::Invalid, $field, $message);
    }

    /**
     * The bank movements are the firm's: its owners and members work with them,
     * and a guest or anyone signed out is refused.
     */
    public static function forbidden(): self
    {
        return new self('forbidden', RefusalKind::Forbidden, null, 'Only the owners and the members of the organisation work with its bank movements.');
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

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why no link to set a new password was sent, or why one did not work. Never
 * whether an account has the address: every address gets the same answer.
 */
final class PasswordResetRefused extends \DomainException implements Refused
{
    /** The installation runs without its screens, so no page could take the new password. */
    public const string NO_RESET_PAGE = 'no_reset_page';
    /** The installation cannot send mail, so the link could not reach anyone. */
    public const string MAIL_UNAVAILABLE = 'mail_unavailable';
    /** The link is unknown, was used or replaced, or has expired. */
    public const string LINK_UNKNOWN = 'link_unknown';

    public const array REASONS = [self::NO_RESET_PAGE, self::MAIL_UNAVAILABLE, self::LINK_UNKNOWN];

    private const array MESSAGES = [
        self::NO_RESET_PAGE => 'This installation runs without its screens, so no password can be reset on it. Its operator sets one on the command line.',
        self::MAIL_UNAVAILABLE => 'This installation cannot send e-mail, so no link to set a new password can be sent.',
        self::LINK_UNKNOWN => 'The link no longer works: it was used, replaced by a newer one, or has expired.',
    ];

    public function __construct(private readonly string $reason)
    {
        if (!\in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown reason "%s".', $reason));
        }
        parent::__construct(self::MESSAGES[$reason]);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function kind(): RefusalKind
    {
        return self::LINK_UNKNOWN === $this->reason ? RefusalKind::NotFound : RefusalKind::Conflict;
    }

    public function field(): ?string
    {
        return null;
    }

    public function details(): array
    {
        return [];
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

/**
 * MONETA gave no usable answer. The code says why; the message is safe to show
 * and never holds the token or a body of the answer.
 */
final class MonetaFailure extends \RuntimeException
{
    public const string REJECTED = 'rejected';
    public const string HISTORY_NEEDS_APPROVAL = 'history_needs_approval';
    public const string RATE_LIMITED = 'rate_limited';
    public const string UNAVAILABLE = 'unavailable';
    public const string UNEXPECTED = 'unexpected';

    private function __construct(private readonly string $failureCode, string $message, private readonly ?\DateTimeImmutable $oldestAllowed = null)
    {
        parent::__construct($message);
    }

    public static function rejected(): self
    {
        return new self(self::REJECTED, 'MONETA refused the access token.');
    }

    public static function historyNeedsApproval(?\DateTimeImmutable $oldestAllowed): self
    {
        return new self(self::HISTORY_NEEDS_APPROVAL, 'MONETA does not allow this token to read that far back; the client has to approve a longer history.', $oldestAllowed);
    }

    public static function rateLimited(): self
    {
        return new self(self::RATE_LIMITED, 'MONETA refuses more requests for now; try again later.');
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE, 'MONETA cannot be reached.');
    }

    public static function unexpected(string $what): self
    {
        return new self(self::UNEXPECTED, $what);
    }

    /**
     * One of the constants of this class.
     */
    public function code(): string
    {
        return $this->failureCode;
    }

    /**
     * The oldest day the token may read, when MONETA names it.
     */
    public function oldestAllowed(): ?\DateTimeImmutable
    {
        return $this->oldestAllowed;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application\Api;

use Foresi\Shared\Domain\Money;

/**
 * @param \DateTimeImmutable|null $on the instant MONETA states the balance for (the moment of the request); the day is the caller's to derive
 */
final readonly class MonetaBalance
{
    public function __construct(
        public Money $amount,
        public ?\DateTimeImmutable $on,
    ) {
    }
}

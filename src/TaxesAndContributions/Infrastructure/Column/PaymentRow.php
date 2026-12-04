<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Column;

use Foresi\Shared\Domain\Money;

/**
 * A payment of the year as its row shows it: the day it falls due, what it pays, its amount (with a
 * plus when it comes in) and its state in a badge.
 */
final readonly class PaymentRow
{
    public function __construct(
        public string $key,
        public \DateTimeImmutable $dueOn,
        public string $due,
        public string $label,
        public Money $money,
        public string $amount,
        public string $state,
        public string $stateLabel,
        public string $tone,
    ) {
    }
}

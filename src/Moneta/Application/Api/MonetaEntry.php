<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application\Api;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Shared\Domain\Money;

/**
 * One booked entry of an account. The amount is positive; the direction carries the sign.
 */
final readonly class MonetaEntry
{
    public function __construct(
        public string $reference,
        public MovementDirection $direction,
        public Money $amount,
        public \DateTimeImmutable $bookedOn,
        public ?string $counterName,
        public ?string $counterAccount,
        public ?string $counterIban,
        public ?string $variableSymbol,
        public ?string $constantSymbol,
        public ?string $specificSymbol,
        public ?string $message,
    ) {
    }
}

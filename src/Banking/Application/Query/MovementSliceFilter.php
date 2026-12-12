<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application\Query;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Domain\MovementState;

/**
 * What a slice of the bank movements is narrowed to, for the API. Every field
 * narrows; the movements that match all of them are listed. The text finds a
 * movement by partner, message, symbol, counter account or amount, as the
 * search of the bank screen does.
 */
final readonly class MovementSliceFilter
{
    public function __construct(
        public ?MovementState $state = null,
        public ?MovementDirection $direction = null,
        public ?string $accountId = null,
        public ?\DateTimeImmutable $bookedFrom = null,
        public ?\DateTimeImmutable $bookedTo = null,
        public string $text = '',
    ) {
    }
}

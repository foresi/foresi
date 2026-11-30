<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Column;

use Foresi\Shared\Domain\Money;

/**
 * One figure of the forecast table: its amount and text, none where nothing is expected, the items
 * it opens and whether it is below the minimum balance.
 */
final readonly class ForecastFigure
{
    public function __construct(
        public ?Money $amount = null,
        public string $text = '',
        public ?string $href = null,
        public bool $below = false,
    ) {
    }
}

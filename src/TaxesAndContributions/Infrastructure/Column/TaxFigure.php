<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Column;

use Foresi\Shared\Domain\Money;

/**
 * A number of the Taxes and contributions page and the steps it opens in the side sheet; none for a
 * total of only some of the rows, whose steps the page does not have.
 */
final readonly class TaxFigure
{
    public function __construct(public Money $amount, public ?string $href = null)
    {
    }
}

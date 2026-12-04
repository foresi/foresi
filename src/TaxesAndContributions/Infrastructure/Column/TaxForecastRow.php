<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Column;

use Foresi\Shared\Domain\Money;

/**
 * A row of the forecast part of the year end: the income and the costs of one source.
 */
final readonly class TaxForecastRow
{
    public function __construct(public string $key, public string $label, public Money $income, public Money $costs)
    {
    }
}

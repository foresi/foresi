<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Column;

/**
 * A row of what the owner keeps: a figure to date and at the year end, either null while the page
 * has none. Its kind is how Ui:DataTable draws it: a levy is a detail of the levies, the levies a
 * subtotal, what the owner keeps the total.
 */
final readonly class SummaryRow
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $kind,
        public ?TaxFigure $toDate,
        public ?TaxFigure $yearEnd,
    ) {
    }

    /**
     * @param 'toDate'|'yearEnd' $column
     */
    public function figure(string $column): ?TaxFigure
    {
        return 'yearEnd' === $column ? $this->yearEnd : $this->toDate;
    }
}

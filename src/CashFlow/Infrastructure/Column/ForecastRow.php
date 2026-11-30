<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Column;

/**
 * One row of the forecast table: the opening balance, money in or out, a category of either, or the
 * closing balance.
 */
final readonly class ForecastRow
{
    public const string OPENING = 'opening';
    public const string CLOSING = 'closing';

    /**
     * @param string               $key     opening, in, out, a category ("out.rent") or closing
     * @param string               $kind    of the row, as Ui:DataTable draws it
     * @param list<ForecastFigure> $figures of each period, in the order of the columns
     * @param ForecastFigure|null  $undated of the "No date" column; null when nothing is without a day
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $label,
        public array $figures,
        public ?ForecastFigure $undated,
    ) {
    }
}

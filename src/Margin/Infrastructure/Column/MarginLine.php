<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Infrastructure\Column;

use Foresi\Margin\Application\MarginFigures;
use Foresi\Margin\Application\View\MarginClientLists;
use Foresi\Shared\Domain\Money;

/**
 * One row of the margin table as its list shows it: the revenue, the costs or the margin of a
 * client, of the firm's own use, of what nobody has claimed or of all rows shown (TOTAL).
 */
final readonly class MarginLine
{
    public const string TOTAL = 'total';

    /**
     * @param string              $key     the row the line belongs to, as MarginRowView keys it, or TOTAL
     * @param string              $kind    client, own, unassigned or TOTAL
     * @param string              $label   what the row is called
     * @param string              $line    one of MarginClientLists::LINES
     * @param list<string>        $months  YYYY-MM, in the order of the columns
     * @param list<MarginFigures> $figures of each month
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $label,
        public string $line,
        public array $months,
        public array $figures,
        public MarginFigures $total,
    ) {
    }

    public function id(): string
    {
        return $this->key.'.'.$this->line;
    }

    /**
     * The amount of its line in some figures.
     */
    public function amount(MarginFigures $figures): Money
    {
        return match ($this->line) {
            MarginClientLists::REVENUE => $figures->revenue,
            MarginClientLists::COSTS => $figures->costs,
            default => $figures->margin,
        };
    }
}

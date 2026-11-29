<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Column;

use Foresi\Deals\Domain\DealLine;

/**
 * A line of a deal as a row of the deal's page: the line, its place among the deal's lines, and
 * what its cells show, as the page words them: the quantity, the billing with the hours logged on
 * its project, the project (a link, or why there is none to show) and the amount.
 */
final readonly class DealLineRow
{
    /**
     * @param array<string, mixed>|string $project
     */
    public function __construct(
        public DealLine $line,
        public int $index,
        public string $quantity,
        public string $billing,
        public array|string $project,
        public string $projectName,
        public string $total,
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Column;

use Foresi\CashFlow\Domain\PlannedItem;

/**
 * A planned item as a row of its list: the item and its next occurrence, null when none is left.
 */
final readonly class PlannedItemRow
{
    public function __construct(public PlannedItem $item, public ?\DateTimeImmutable $next)
    {
    }
}

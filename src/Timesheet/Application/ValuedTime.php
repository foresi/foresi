<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;

/**
 * An entry of time not invoiced yet, with the rate it would be invoiced at
 * now; null when it has none.
 */
final readonly class ValuedTime
{
    public function __construct(
        public TimeEntryRow $entry,
        public ?Money $rate,
    ) {
    }

    public function minutes(): int
    {
        return (int) $this->entry->minutes;
    }
}

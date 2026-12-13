<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure;

use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\TimeRates;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The rate of the first TimeRates that gives one: the billing of time
 * (Integration/Invoicing) when Invoicing is installed. Without one, time has
 * no rate.
 */
final readonly class CollectedTimeRates implements TimeRates
{
    /**
     * @param iterable<TimeRates> $rates
     */
    public function __construct(
        #[AutowireIterator(TimeRates::TAG)]
        private iterable $rates,
    ) {
    }

    public function rate(string $projectId, string $membershipId): ?Money
    {
        foreach ($this->rates as $rates) {
            $rate = $rates->rate($projectId, $membershipId);
            if ($rate instanceof Money) {
                return $rate;
            }
        }

        return null;
    }
}

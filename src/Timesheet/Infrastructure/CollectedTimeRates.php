<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure;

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

    public function rates(array $people): array
    {
        $rates = [];
        foreach ($this->rates as $source) {
            foreach ($source->rates($people) as $projectId => $byPerson) {
                // The first rate given wins.
                $rates[$projectId] = ($rates[$projectId] ?? []) + $byPerson;
            }
        }

        return $rates;
    }

    public function projectRates(array $projectIds): array
    {
        $rates = [];
        foreach ($this->rates as $source) {
            // The first rate given wins.
            $rates += $source->projectRates($projectIds);
        }

        return $rates;
    }
}

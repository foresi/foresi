<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing;

use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\TimeRates;

/**
 * The rate time would be invoiced at now, by the levels of RateResolver, for
 * the value of time not invoiced yet (ADR 0057).
 */
final readonly class InvoicingTimeRates implements TimeRates
{
    public function __construct(private RateResolver $resolver)
    {
    }

    public function rates(array $people): array
    {
        return array_map(
            static fn (array $byPerson): array => array_map(static fn (ResolvedRate $rate): Money => $rate->rate, $byPerson),
            $this->resolver->resolveMany($people),
        );
    }

    public function projectRates(array $projectIds): array
    {
        return array_map(static fn (ResolvedRate $rate): Money => $rate->rate, $this->resolver->resolveProjects($projectIds));
    }
}

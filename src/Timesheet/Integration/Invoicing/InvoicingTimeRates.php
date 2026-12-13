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
 * the value of time not invoiced yet (ADR 0056).
 */
final readonly class InvoicingTimeRates implements TimeRates
{
    public function __construct(private RateResolver $resolver)
    {
    }

    public function rate(string $projectId, string $membershipId): ?Money
    {
        try {
            return $this->resolver->resolve($projectId, $membershipId)?->rate;
        } catch (UnknownRateTarget) {
            return null;
        }
    }
}

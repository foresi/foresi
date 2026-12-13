<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;

/**
 * The hourly rate a person's time on a project would be invoiced at now, for
 * the value of time not invoiced yet (ADR 0056). The billing of time answers
 * it when Invoicing is installed; without it time has no rate and no value.
 * The first rate given wins. Implementations are tagged TAG by autoconfiguration.
 */
interface TimeRates
{
    public const string TAG = 'foresi.timesheet.time_rates';

    /**
     * @return Money|null the rate per hour; null when none is set or the project or person is unknown
     */
    public function rate(string $projectId, string $membershipId): ?Money;
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;

/**
 * The hourly rate a person's time on a project would be invoiced at now, for
 * the value of time not invoiced yet (ADR 0057). The billing of time answers
 * it when Invoicing is installed; without it time has no rate and no value.
 * The first rate given wins. Implementations are tagged TAG by autoconfiguration.
 */
interface TimeRates
{
    public const string TAG = 'foresi.timesheet.time_rates';

    /**
     * The rates of many people's time on many projects at once, in a few
     * reads whatever their number.
     *
     * @param array<string, list<string>> $people the membership ids by project id
     *
     * @return array<string, array<string, Money>> the rates per hour by project id and membership id; a pair without one, or unknown, is missing
     */
    public function rates(array $people): array;

    /**
     * The rate of each project whoever works on it, as for hours of a budget
     * nobody has logged yet: the rate a module sets for the project, its own or
     * its client's, never a person's. In a few reads whatever their number.
     *
     * @param list<string> $projectIds
     *
     * @return array<string, Money> the rates per hour by project id; a project without one, or unknown, is missing
     */
    public function projectRates(array $projectIds): array;
}

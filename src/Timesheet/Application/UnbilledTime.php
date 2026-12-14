<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;

/**
 * The time waiting to be invoiced, as money (ADR 0057): billable, not
 * invoiced, finished and not in the trash, each entry at the rate invoicing
 * would take now (TimeRates). Harvest's uninvoiced report, Clockify's
 * "invoiced = no" with amounts. It holds only the time the person sees and
 * checks no role: whoever shows the money decides who may see rates.
 * Computed on read; nothing is stored.
 */
final readonly class UnbilledTime
{
    public function __construct(
        private TimeQueries $time,
        private TimeRates $rates,
    ) {
    }

    /**
     * The unbilled time a report's filter holds, oldest first, with its rates.
     * A filter of non-billable or of invoiced time holds none.
     *
     * @return list<ValuedTime>
     */
    public function entries(TimeReportFilter $filter): array
    {
        if (false === $filter->billable || true === $filter->invoiced) {
            return [];
        }
        $unbilled = new TimeReportFilter($filter->from, $filter->until, $filter->projectId, $filter->clientId, $filter->membershipId, true, false, $filter->conditions, $filter->text);
        $entries = [];
        $people = [];
        foreach ($this->time->reportEntries($unbilled) as $entry) {
            // A timer that still runs has no minutes yet.
            if (null === $entry->minutes) {
                continue;
            }
            $entries[] = $entry;
            $people[$entry->projectId][$entry->membershipId] = true;
        }
        // The rates of all the time in one question, so more time asks no more reads.
        $rates = [] === $people ? [] : $this->rates->rates(array_map(array_keys(...), $people));

        return array_map(static fn (TimeEntryRow $entry): ValuedTime => new ValuedTime($entry, $rates[$entry->projectId][$entry->membershipId] ?? null), $entries);
    }

    /**
     * The unbilled time of the filter by project, by the project's name.
     *
     * @return list<UnbilledProject>
     */
    public function byProject(TimeReportFilter $filter): array
    {
        $groups = [];
        foreach ($this->entries($filter) as $time) {
            $groups[$time->entry->projectId][] = $time;
        }
        $projects = [];
        foreach ($groups as $projectId => $times) {
            $first = $times[0]->entry;
            $last = $times[array_key_last($times)]->entry;
            $projects[] = new UnbilledProject(
                $projectId,
                $first->projectName,
                $first->clientId,
                $first->clientName,
                UnbilledValue::of($times),
                $first->workedOn,
                $last->workedOn,
            );
        }
        usort($projects, static function (UnbilledProject $a, UnbilledProject $b): int {
            $byName = strnatcasecmp($a->projectName, $b->projectName);

            return 0 === $byName ? strcmp($a->projectId, $b->projectId) : $byName;
        });

        return $projects;
    }
}

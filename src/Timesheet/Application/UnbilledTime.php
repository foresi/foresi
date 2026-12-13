<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;
use Foresi\Work\Application\WorkQueries;

/**
 * The time waiting to be invoiced, as money (ADR 0056): billable, not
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
        private WorkQueries $work,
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
        /** @var array<string, ?Money> $rates */
        $rates = [];
        $times = [];
        foreach ($this->time->reportEntries($unbilled) as $entry) {
            // A timer that still runs has no minutes yet.
            if (null === $entry->minutes || $entry->running) {
                continue;
            }
            $pair = $entry->projectId.'/'.$entry->membershipId;
            if (!\array_key_exists($pair, $rates)) {
                $rates[$pair] = $this->rates->rate($entry->projectId, $entry->membershipId);
            }
            $times[] = new ValuedTime($entry, $rates[$pair]);
        }

        return $times;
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
        if ([] === $groups) {
            return [];
        }
        $clients = $this->clients();
        $projects = [];
        foreach ($groups as $projectId => $times) {
            $first = $times[0]->entry;
            $last = $times[array_key_last($times)]->entry;
            $projects[] = new UnbilledProject(
                $projectId,
                $first->projectName,
                $clients[$projectId] ?? null,
                $first->clientName,
                UnbilledValue::of($times),
                $first->workedOn,
                $last->workedOn,
            );
        }
        usort($projects, static fn (UnbilledProject $a, UnbilledProject $b): int => 0 !== strnatcasecmp($a->projectName, $b->projectName) ? strnatcasecmp($a->projectName, $b->projectName) : strcmp($a->projectId, $b->projectId));

        return $projects;
    }

    /**
     * The client of each project the person sees, archived ones included.
     *
     * @return array<string, ?string> by project id
     */
    private function clients(): array
    {
        $clients = [];
        foreach ([...$this->work->projects(), ...$this->work->projects(true)] as $project) {
            $clients[$project->id] = $project->clientId;
        }

        return $clients;
    }
}

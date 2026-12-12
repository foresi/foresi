<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

/**
 * The read side of time, under the same rule as the work it is logged on: an
 * entry is seen with its task, or with the whole project when it has no task.
 * Time on a task in the trash is left out, as the task is.
 */
interface TimeQueries
{
    /**
     * Null when the person does not see the task.
     */
    public function ofTask(string $taskId): ?TaskTime;

    /**
     * The week of the day for the person, the signed-in one by default. Only an
     * owner reads the week of someone else; null otherwise, and for no one. A text narrows
     * its entries to those whose note, task, project or client holds it, whatever its case.
     */
    public function week(\DateTimeImmutable $day, ?string $membershipId = null, string $text = ''): ?TimeWeek;

    /**
     * The timer the signed-in person runs, if any, whatever they see now.
     */
    public function running(): ?TimeEntryRow;

    /**
     * The task as a place to log time on, for the signed-in person: null when
     * they may not, a guest, a task they do not see or of an archived project.
     */
    public function taskTarget(string $taskId): ?TimeTarget;

    /**
     * The project as a place to log time without a task: null unless the
     * whole project is open to the person and it is not archived.
     */
    public function projectTarget(string $projectId): ?TimeTarget;

    /**
     * The tasks of the project the signed-in person may log time on, by
     * title: none for a guest, a project they do not see or an archived one.
     *
     * @return list<TimeTarget>
     */
    public function taskTargets(string $projectId): array;

    /**
     * The time the signed-in person sees in the period, with its totals by
     * the grouping and a page of its entries. Running timers are left out.
     */
    public function report(TimeReportFilter $filter, TimeGrouping $grouping, int $page = 1): TimeReport;

    /**
     * Every entry of the report, oldest first, read in batches for a file.
     *
     * @return iterable<TimeEntryRow>
     */
    public function reportEntries(TimeReportFilter $filter): iterable;

    /**
     * The timers that still run, of the report's filter but for their minutes,
     * which they have none of yet; oldest first.
     *
     * @return list<TimeEntryRow>
     */
    public function runningEntries(TimeReportFilter $filter): array;

    /**
     * An entry the signed-in person may change, as its line; null otherwise.
     */
    public function editable(string $entryId): ?TimeEntryRow;

    /**
     * The time in the trash of the project that the person sees, the last
     * deleted first; nothing for whom does not see time.
     *
     * @return list<TrashedTime>
     */
    public function trash(string $projectId): array;

    public function trashCount(string $projectId): int;

    /**
     * The time entries the person sees, running timers included, newest first,
     * those after the id, at most limit of them: a slice of the API. Guests see none.
     *
     * @return list<TimeEntryRow> by id, the newest first
     */
    public function slice(TimeEntrySliceFilter $filter, ?string $afterId, int $limit): array;

    /**
     * An entry the person sees, out of the trash.
     */
    public function entry(string $entryId): ?TimeEntryRow;
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api;

use Foresi\Shared\Domain\Id;
use Foresi\Timesheet\Application\TimeQueries;

/**
 * The time read by cursor, for the REST API and MCP alike, as Work reads its
 * lists: the newest first, a limit between 1 and 100 and one row more read to
 * know whether more follow. A cursor that is no id lists nothing.
 */
final readonly class TimesheetLists
{
    /** The most entries one page holds, as Work's lists. */
    public const int MAX_LIMIT = 100;

    public function __construct(private TimeQueries $time)
    {
    }

    public function timeEntries(TimeEntryListQuery $query, ?string $afterId): TimePage
    {
        if (null !== $afterId && !Id::isValid($afterId)) {
            return new TimePage([], null);
        }
        $limit = max(1, min($query->limit, self::MAX_LIMIT));
        $rows = $this->time->slice($query->filter(), $afterId, $limit + 1);
        $next = null;
        if (\count($rows) > $limit) {
            $rows = \array_slice($rows, 0, $limit);
            $next = $rows[$limit - 1]->id;
        }

        return new TimePage(array_map(TimesheetJson::timeEntry(...), $rows), $next);
    }
}

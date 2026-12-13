<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;
use Foresi\Timesheet\Domain\TimeEntry;

/**
 * A partial change of a time entry over the API and MCP, as the time screens
 * edit it: a field left out keeps its value. Its project and person never change.
 */
#[Operation(
    name: 'time_entries.update',
    method: 'PATCH',
    path: '/api/v1/time-entries/{entryId}',
    tool: 'foresi_update_time_entry',
    scope: 'time_entries:write',
    title: 'Change a time entry',
    description: 'Changes the fields given of a time entry and keeps the rest; its project and person never change, its task only to another of the project or to none (null). Give minutes, or started_at and ended_at, not both; left out, the time stays as it is. Only whoever logged it or an owner may (time_not_yours). Invoiced time (time_invoiced) and a running timer (timer_running) do not change.',
    response: 'TimeEntry',
)]
final readonly class UpdateTimeEntryInput
{
    public function __construct(
        #[Field('The id of the time entry.', format: 'uuid')]
        public string $entryId,
        #[Field('A task of the project; null for none.', format: 'uuid')]
        public string|Omitted|null $taskId = new Omitted(),
        #[Field('The day worked, YYYY-MM-DD.', format: 'date')]
        public string|Omitted $workedOn = new Omitted(),
        #[Field('How long, in minutes.')]
        public int|Omitted $minutes = new Omitted(),
        #[Field('When the work started, ISO 8601 with the offset.', format: 'date-time')]
        public string|Omitted $startedAt = new Omitted(),
        #[Field('When the work ended, ISO 8601 with the offset.', format: 'date-time')]
        public string|Omitted $endedAt = new Omitted(),
        #[Field('What was done.', maxLength: TimeEntry::MAX_NOTE_LENGTH)]
        public string|Omitted $note = new Omitted(),
        #[Field('Whether it is billed to the client.')]
        public bool|Omitted $billable = new Omitted(),
    ) {
    }
}

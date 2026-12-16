<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Takes a time entry out of the trash over the API and MCP, as the trash of time does.
 */
#[Operation(
    name: 'time_entries.restore',
    method: 'POST',
    path: '/api/v1/time-entries/{entryId}/restore',
    tool: 'foresi_restore_time_entry',
    scope: 'time_entries:write',
    title: 'Restore a time entry',
    description: 'Takes a time entry out of the trash as it was. Only whoever logged it or an owner may (time_not_yours); time on a task in the trash comes back once the task does (time_task_in_trash).',
    response: 'TimeEntry',
)]
final readonly class RestoreTimeEntryInput
{
    public function __construct(
        #[Field('The id of the time entry in the trash.', format: 'uuid')]
        public string $entryId,
    ) {
    }
}

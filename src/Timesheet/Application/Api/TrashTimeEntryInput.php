<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Puts a time entry in the trash over the API and MCP, as the time screens delete it.
 */
#[Operation(
    name: 'time_entries.trash',
    method: 'POST',
    path: '/api/v1/time-entries/{entryId}/trash',
    tool: 'foresi_trash_time_entry',
    scope: 'time_entries:write',
    title: 'Trash a time entry',
    description: 'Puts a time entry in the trash: it counts nowhere, and it is purged after 30 days; a running timer is stopped first. Only whoever logged it or an owner may (time_not_yours); invoiced time is refused (time_invoiced). Ask the person before you call it. Bring it back with foresi_restore_time_entry.',
    destructive: true,
)]
final readonly class TrashTimeEntryInput
{
    public function __construct(
        #[Field('The id of the time entry.', format: 'uuid')]
        public string $entryId,
    ) {
    }
}

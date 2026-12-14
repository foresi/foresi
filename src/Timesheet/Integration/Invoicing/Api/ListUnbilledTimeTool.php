<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;
use Foresi\Shared\Contract\Refused;

/**
 * The time waiting to be invoiced, as GET /api/v1/time-entries/unbilled answers it.
 */
final readonly class ListUnbilledTimeTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private UnbilledTimeApi $api)
    {
    }

    public function name(): string
    {
        return 'foresi_list_unbilled_time';
    }

    public function title(): string
    {
        return 'Time waiting to be invoiced';
    }

    public function scope(): string
    {
        return 'time_entries:read';
    }

    public function description(): string
    {
        return 'Lists the billable time that is not invoiced yet, finished and not in the trash, by project: project_id, project_name, client_id, client_name, first_worked_on, last_worked_on, minutes, hours (rounded to a hundredth, as an invoice bills them), unrated_minutes (time without an hourly rate, worth nothing until one is set) and amounts, one per currency, at the rates invoicing would take now; and the total. Amounts in different currencies are never added together. '
            .'Narrow it with client_id, project_id, or until (YYYY-MM-DD, the time worked on or before that day, such as the end of last month). Invoice it with foresi_preview_time_invoice and foresi_invoice_time. Only an owner may (owner_only); the token needs hourly_rates:read as well, as the amounts show rates.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'client_id' => ToolSchema::idSchema('Only the time of this client\'s projects.'),
                'project_id' => ToolSchema::idSchema('Only the time of this project.'),
                'until' => ToolSchema::dateSchema('Only the time worked on or before this day.'),
            ],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $unbilled = $this->api->of(ToolSchema::text($arguments, 'client_id'), ToolSchema::text($arguments, 'project_id'), ToolSchema::text($arguments, 'until'));
        } catch (Refused $refused) {
            throw ToolRefusal::of($refused);
        }
        \assert(\is_array($unbilled['projects']));

        return new ToolOutput($unbilled, \sprintf('%d projects have time waiting to be invoiced.', \count($unbilled['projects'])));
    }

    public function staffOnly(): bool
    {
        return true;
    }
}

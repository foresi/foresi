<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;
use Foresi\Shared\Contract\Refused;
use Foresi\Timesheet\Infrastructure\Api\ProjectBudgetListApi;

/**
 * The time budgets of the projects side by side, as GET /api/v1/project-budgets answers them.
 */
final readonly class ListProjectBudgetsTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private ProjectBudgetListApi $api)
    {
    }

    public function name(): string
    {
        return 'foresi_list_project_budgets';
    }

    public function title(): string
    {
        return 'Time budgets of the projects';
    }

    public function scope(): string
    {
        return 'projects:read';
    }

    public function description(): string
    {
        return 'Lists the projects with a time budget, by name: project_id, project_name, client_id, client_name, archived, counting (all or billable time uses the budget), hours, used_hours, left_hours and the same in minutes (left is negative over budget), used_percent, over_budget; '
            .'for an owner whose token has hourly_rates:read also rate (the hourly rate invoicing would take for hours nobody logged yet, null without one) and left_amount (the hours left at the rate, zero over budget, null without a rate), and total.left_amounts per currency, never converted. '
            .'Archived projects are left out unless archived is true; over true keeps the projects over budget. Narrow it with client_id or project_id. Logged time leaves the budget at once: see foresi_list_unbilled_time for the time not invoiced. One project\'s changes: foresi_get_project_budget.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'client_id' => ToolSchema::idSchema('Only the budgets of this client\'s projects.'),
                'project_id' => ToolSchema::idSchema('Only the budget of this project.'),
                'archived' => ['type' => 'boolean', 'description' => 'true lists the budgets of archived projects too.'],
                'over' => ['type' => 'boolean', 'description' => 'true lists only the projects over budget.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $budgets = $this->api->of(ToolSchema::text($arguments, 'client_id'), ToolSchema::text($arguments, 'project_id'), ToolSchema::flag($arguments, 'archived'), ToolSchema::flag($arguments, 'over'));
        } catch (Refused $refused) {
            throw ToolRefusal::of($refused);
        }
        \assert(\is_array($budgets['projects']));

        return new ToolOutput($budgets, \sprintf('%d projects have a time budget.', \count($budgets['projects'])));
    }

    /**
     * Budgets are internal to the organisation: a guest's agent never sees the tool.
     */
    public function staffOnly(): bool
    {
        return true;
    }
}

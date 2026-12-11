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
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Application\TimeRefused;
use Foresi\Timesheet\Infrastructure\Api\ProjectHourlyRateApiController;
use Foresi\Timesheet\Infrastructure\Api\TimesheetJson;
use Foresi\Work\Application\WorkRefused;

/**
 * The project's own hourly rate, as GET /api/v1/projects/{id}/hourly-rate writes it.
 */
final readonly class GetProjectHourlyRateTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private ProjectTimeSettings $settings)
    {
    }

    public function name(): string
    {
        return 'foresi_get_project_hourly_rate';
    }

    public function title(): string
    {
        return 'Get the hourly rate of a project';
    }

    public function scope(): string
    {
        return ProjectHourlyRateApiController::READ_SCOPE;
    }

    public function description(): string
    {
        return 'Returns the project\'s own hourly rate, {project_id, hourly_rate: {amount_minor, currency, minor_units} or null for none}, for an owner only (owner_only). '
            .'It prices the project\'s billable time when it is invoiced, after the rate of a deal line linked to the project and before the client\'s and the person\'s, which this tool never shows.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['project_id' => ToolSchema::idSchema('The id of the project, as foresi_search_projects returns it.')],
            'required' => ['project_id'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        $projectId = ToolSchema::text($arguments, 'project_id') ?? '';
        try {
            $rate = $this->settings->ownHourlyRate($projectId);
        } catch (TimeRefused|WorkRefused $refused) {
            throw ToolRefusal::of($refused);
        }

        return new ToolOutput(TimesheetJson::hourlyRate($projectId, $rate), $rate instanceof \Foresi\Shared\Domain\Money ? 'The hourly rate of the project.' : 'The project has no hourly rate of its own.');
    }

    public function staffOnly(): bool
    {
        return true;
    }
}

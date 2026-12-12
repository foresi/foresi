<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Mcp;

use Foresi\CashFlow\Application\CashFlowRefused;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\CashFlow\Infrastructure\Api\Operation\ScenarioAnswer;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;

/**
 * The scenarios of the plan, as GET /api/v1/cash-flow/scenarios writes them.
 */
final readonly class ListScenariosTool implements ReadTool
{
    public function __construct(private Scenarios $scenarios, private ScenarioAnswer $answer)
    {
    }

    public function name(): string
    {
        return 'foresi_list_scenarios';
    }

    public function title(): string
    {
        return 'List scenarios';
    }

    public function scope(): string
    {
        return 'cashflow:read';
    }

    public function description(): string
    {
        return 'Returns the scenarios of the plan in their order: {scenarios} with the id, name, main (true for the one the forecast reads by default), position and the number of planned items in it. '
            .'A scenario is a named version of the plan: the facts are the same in every one, and only the planned items that belong to it differ (scenario_ids of a planned item). '
            .'Use an id with foresi_cash_flow_forecast (scenario, compare), foresi_change_scenario or foresi_delete_scenario, or in scenario_ids of foresi_create_planned_item and foresi_change_planned_item.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $scenarios = $this->scenarios->all();
        } catch (CashFlowRefused $refused) {
            throw CashFlowToolRefusal::of($refused);
        }
        $count = \count($scenarios);

        return new ToolOutput(
            ['scenarios' => array_map($this->answer->row(...), $scenarios)],
            1 === $count ? '1 scenario.' : \sprintf('%d scenarios, in their order.', $count),
        );
    }
}

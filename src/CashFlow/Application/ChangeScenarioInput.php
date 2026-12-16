<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Domain\Scenario;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A partial change of a scenario: its name, its place in the order, or
 * making it the main one. A field left out keeps its value.
 */
#[Operation(
    name: 'cashflow.scenarios.change',
    method: 'PATCH',
    path: '/api/v1/cash-flow/scenarios/{scenarioId}',
    tool: 'foresi_change_scenario',
    scope: 'cashflow:write',
    title: 'Change a scenario',
    description: 'Renames a scenario, moves it in the order, or makes it the main one: the scenario the forecast, its figures and the minimum balance read when no other is asked for. Only true is taken for main; make another scenario main instead. Its planned items are changed on the items, with scenario_ids of foresi_change_planned_item.',
    response: 'CashFlowScenario',
)]
final readonly class ChangeScenarioInput
{
    public function __construct(
        #[Field('The id of the scenario.', format: 'uuid')]
        public string $scenarioId,
        #[Field('Its new name, unique in the firm.', maxLength: Scenario::MAX_NAME)]
        public string|Omitted $name = new Omitted(),
        #[Field('true makes it the main scenario; the one that was main stops being it.')]
        public bool|Omitted $main = new Omitted(),
        #[Field('Its place in the order, counted from 0; the others move to make room.')]
        public int|Omitted $position = new Omitted(),
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A scenario deleted; its planned items stay.
 */
#[Operation(
    name: 'cashflow.scenarios.delete',
    method: 'DELETE',
    path: '/api/v1/cash-flow/scenarios/{scenarioId}',
    tool: 'foresi_delete_scenario',
    scope: 'cashflow:write',
    title: 'Delete a scenario',
    description: 'Deletes a scenario of the plan; it cannot be restored. Its planned items stay and keep their other scenarios; an item left in no scenario is counted in none until it is put in one. The main scenario cannot be deleted (main_scenario): make another one main first.',
    destructive: true,
)]
final readonly class DeleteScenarioInput
{
    public function __construct(
        #[Field('The id of the scenario.', format: 'uuid')]
        public string $scenarioId,
    ) {
    }
}

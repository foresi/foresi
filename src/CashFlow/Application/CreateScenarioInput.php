<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Domain\Scenario;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A new scenario of the plan (ADR 0055), empty or with the planned items of another.
 */
#[Operation(
    name: 'cashflow.scenarios.create',
    method: 'POST',
    path: '/api/v1/cash-flow/scenarios',
    tool: 'foresi_create_scenario',
    scope: 'cashflow:write',
    title: 'Create a scenario',
    description: 'Creates a named version of the plan, such as "Must pay" or "Lean month", after the others. The facts (documents, recurring invoices, the tax estimate, the bank) are the same in every scenario; a scenario differs only in the planned items that belong to it. With copy_from it starts with the planned items of that scenario (the items are shared, not copied); without it, it is empty. Planned items created later belong to every scenario unless they name theirs. Read the forecast of a scenario with foresi_cash_flow_forecast and its scenario argument.',
    status: 201,
    response: 'CashFlowScenario',
)]
final readonly class CreateScenarioInput
{
    public function __construct(
        #[Field('Its name, unique in the firm.', maxLength: Scenario::MAX_NAME)]
        public string $name,
        #[Field('The id of the scenario whose planned items it starts with; none for an empty scenario.', format: 'uuid')]
        public ?string $copyFrom = null,
    ) {
    }
}

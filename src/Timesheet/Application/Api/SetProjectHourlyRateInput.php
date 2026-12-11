<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The project's own hourly rate, as an owner sets it in the project's settings.
 */
#[Operation(
    name: 'time_entries.project_hourly_rate.set',
    method: 'PUT',
    path: '/api/v1/projects/{projectId}/hourly-rate',
    tool: 'foresi_set_project_hourly_rate',
    scope: 'hourly_rates:write',
    title: 'Set the hourly rate of a project',
    description: 'Sets the project\'s own hourly rate, which prices its billable time when it is invoiced, or takes it away with amount null: the rate of the deal line linked to the project comes first, then this one, then the client\'s, then the person\'s. '
        .'Zero is a rate, for work that is not charged. A currency other than the firm\'s is accepted here and refused when the time is invoiced. Time already invoiced keeps its rate. '
        .'Only an owner may (owner_only), on a project that is not archived (archived). Answers the rate as foresi_get_project_hourly_rate does.',
    response: 'ProjectHourlyRate',
    staffOnly: true,
)]
final readonly class SetProjectHourlyRateInput
{
    public function __construct(
        #[Field('The id of the project.', format: 'uuid')]
        public string $projectId,
        #[Field('The rate per hour, zero or more, a decimal string with at most two decimals such as "1500.00"; null takes the project\'s own rate away.')]
        public ?string $amount,
        #[Field('The ISO 4217 code of the rate, such as CZK; required with an amount.', maxLength: 3)]
        public ?string $currency = null,
    ) {
    }
}

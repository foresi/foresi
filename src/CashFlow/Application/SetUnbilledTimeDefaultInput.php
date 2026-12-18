<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * When the forecast assumes unbilled time is invoiced if its project gives no day.
 */
#[Operation(
    name: 'cashflow.unbilled_time_default.set',
    method: 'POST',
    path: '/api/v1/cash-flow/unbilled-time-default',
    tool: 'foresi_set_unbilled_time_default',
    scope: 'cashflow:write',
    title: 'Set when unbilled time is assumed to be invoiced',
    description: 'Sets the firm\'s rule for the unbilled time of a project without its own invoicing day: none keeps it undated, outside every balance (the default); end_of_month counts it as invoiced on the last day of the current month, its money coming in the client\'s due days later. A project\'s own day, set with foresi_set_expected_date on the subject project_unbilled_time, comes first. foresi_cash_flow_forecast answers the rule as unbilled_time_default.',
    response: 'CashFlowSettings',
)]
final readonly class SetUnbilledTimeDefaultInput
{
    public function __construct(
        #[Field('none or end_of_month.', enum: [UnbilledTimeDefault::None->value, UnbilledTimeDefault::EndOfMonth->value])]
        public string $unbilledTimeDefault,
    ) {
    }
}

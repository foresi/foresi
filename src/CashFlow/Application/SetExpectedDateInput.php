<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Domain\ExpectedDate;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * When a document is really expected to be paid, or the unbilled time of a
 * project to be invoiced (project_unbilled_time, which Timesheet keeps).
 */
#[Operation(
    name: 'cashflow.expected_dates.set',
    method: 'POST',
    path: '/api/v1/cash-flow/expected-dates',
    tool: 'foresi_set_expected_date',
    scope: 'cashflow:write',
    title: 'Set when a document is expected to be paid, or a project\'s time invoiced',
    description: 'Sets the day a document is expected to be paid, which replaces its due date in the forecast, for example for an overdue invoice the customer promised to pay next week. The subject is the subject.type and subject.id of a forecast item with certainty document. For the subject type project_unbilled_time with the id of a project, it sets instead the day the project\'s unbilled time is to be invoiced: the forecast then counts that time as money in the client\'s due days later (14 without them), before the firm\'s unbilled_time_default, and the day stays for the time logged after an invoice until it is changed. Setting it again moves it; foresi_clear_expected_date removes it.',
    response: 'CashFlowExpectedDate',
)]
final readonly class SetExpectedDateInput
{
    public function __construct(
        #[Field('The type of the subject, as a forecast item names it, such as "invoice" or "project_unbilled_time".', maxLength: ExpectedDate::MAX_SUBJECT_TYPE)]
        public string $subjectType,
        #[Field('The id of the subject, as a forecast item names it.', maxLength: ExpectedDate::MAX_SUBJECT_ID)]
        public string $subjectId,
        #[Field('The day it is expected to be paid, or the project\'s time to be invoiced, ISO 8601.', format: 'date')]
        public string $expectedOn,
    ) {
    }
}

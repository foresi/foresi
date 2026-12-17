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
 * A document that is expected on its due date again.
 */
#[Operation(
    name: 'cashflow.expected_dates.clear',
    method: 'DELETE',
    path: '/api/v1/cash-flow/expected-dates/{subjectType}/{subjectId}',
    tool: 'foresi_clear_expected_date',
    scope: 'cashflow:write',
    title: 'Clear when a document is expected to be paid, or a project\'s time invoiced',
    description: 'Removes the expected day of a document, so the forecast uses its due date again; for the subject type project_unbilled_time with the id of a project, the day its unbilled time is invoiced, so the firm\'s unbilled_time_default applies again. Clearing one that is not set changes nothing.',
    response: 'CashFlowExpectedDate',
)]
final readonly class ClearExpectedDateInput
{
    public function __construct(
        #[Field('The type of the subject, such as "invoice" or "project_unbilled_time".', maxLength: ExpectedDate::MAX_SUBJECT_TYPE)]
        public string $subjectType,
        #[Field('The id of the subject.', maxLength: ExpectedDate::MAX_SUBJECT_ID)]
        public string $subjectId,
    ) {
    }
}

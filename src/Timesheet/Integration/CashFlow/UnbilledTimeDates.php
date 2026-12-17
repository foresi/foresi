<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Contract\ExpectedDateKeeper;
use Foresi\Timesheet\Application\ProjectTimeSettings;

/**
 * The day a project's unbilled time is to be invoiced, which
 * foresi_set_expected_date sets on the subject project_unbilled_time with the
 * project's id, kept beside the project in its time settings. Whoever manages
 * the project sets it; UnbilledTimeFlows dates the time by it.
 */
final readonly class UnbilledTimeDates implements ExpectedDateKeeper
{
    public function __construct(private ProjectTimeSettings $settings)
    {
    }

    public function subjectType(): string
    {
        return UnbilledTimeFlows::SUBJECT;
    }

    public function expect(string $subjectId, \DateTimeImmutable $on): void
    {
        $this->settings->planInvoiceOn($subjectId, new \DateTimeImmutable($on->format('Y-m-d')));
    }

    public function clear(string $subjectId): void
    {
        $this->settings->planInvoiceOn($subjectId, null);
    }
}

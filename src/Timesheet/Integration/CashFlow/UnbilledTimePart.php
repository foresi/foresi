<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Contract\PlannedInvoice;
use Foresi\Timesheet\Application\UnbilledValue;

/**
 * The unbilled time of a project that waits for one invoice: what it is worth,
 * the invoice, whether its day has passed and the client's due days.
 */
final readonly class UnbilledTimePart
{
    public function __construct(
        public string $projectId,
        public string $projectName,
        public ?string $clientId,
        public UnbilledValue $value,
        public PlannedInvoice $invoice,
        public bool $late,
        public int $dueDays,
    ) {
    }
}

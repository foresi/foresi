<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing;

use Foresi\Invoicing\Contract\BilledWorkHolder;
use Foresi\Timesheet\Application\TimeEntries;

/**
 * An invoice bills time while any entry names it, so its lines are not
 * replaced over the API, which would move the time by position.
 */
final readonly class InvoicedTime implements BilledWorkHolder
{
    public function __construct(private TimeEntries $entries)
    {
    }

    public function bills(string $invoiceId): bool
    {
        return [] !== $this->entries->idsInvoicedBy($invoiceId);
    }
}

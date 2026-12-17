<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing;

use Foresi\Invoicing\Contract\InvoicingDefaults;
use Foresi\Invoicing\Contract\PartyInvoicingDefaults;
use Foresi\Timesheet\Application\ClientDueDays;

/**
 * The due days of the clients' invoicing defaults, in one read, which the
 * cash flow dates their unbilled time by.
 */
final readonly class InvoicingClientDueDays implements ClientDueDays
{
    public function __construct(private PartyInvoicingDefaults $defaults)
    {
    }

    public function dueDays(array $clientIds): array
    {
        return [] === $clientIds ? [] : array_map(static fn (InvoicingDefaults $defaults): int => $defaults->dueDays, $this->defaults->ofParties($clientIds));
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

/**
 * How many days after issue an invoice to each client is due, read for many
 * clients at once: the billing of time (Integration/Invoicing) gives them
 * when Invoicing is installed.
 */
interface ClientDueDays
{
    public const string TAG = 'foresi.timesheet.client_due_days';

    /**
     * @param list<string> $clientIds
     *
     * @return array<string, int> by client id; a client it knows nothing of is missing
     */
    public function dueDays(array $clientIds): array;
}

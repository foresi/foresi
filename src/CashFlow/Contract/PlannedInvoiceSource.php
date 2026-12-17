<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

/**
 * Where the day of a planned invoice comes from. Since module API 4.5.
 */
enum PlannedInvoiceSource: string
{
    /** Someone set it on the project, the day its unbilled time is invoiced. */
    case Project = 'project';
    /** The firm's default rule gave it (UnbilledTimeDefault). */
    case Default = 'default';
    /** Nothing gives it one: the flow is undated. */
    case None = 'none';
}

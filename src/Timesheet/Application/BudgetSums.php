<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

/**
 * The budget of one project and the time logged on it, all of it and the
 * billable part, in minutes, as the list of budgets reads them in one go.
 */
final readonly class BudgetSums
{
    public function __construct(
        public string $projectId,
        public int $budgetMinutes,
        public int $allMinutes,
        public int $billableMinutes,
    ) {
    }
}

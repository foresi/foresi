<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Timesheet\Domain\ProjectBudgetChange;
use Foresi\Work\Contract\ProjectRef;

/**
 * The time budgets of projects: their changes, and the time and the task
 * estimates they are set against.
 */
interface ProjectBudgetStore
{
    public function change(string $id): ?ProjectBudgetChange;

    /**
     * @return list<ProjectBudgetChange> the latest date first, the latest entered first on a day
     */
    public function changes(ProjectRef $project): array;

    /**
     * The sum of the project's changes in minutes, or null for a project without any.
     */
    public function budgetMinutes(ProjectRef $project): ?int;

    /**
     * Holds the project until the end of the transaction, so that two changes
     * at once each see the other's sum, and answers the sum of its changes in
     * minutes, 0 without any.
     */
    public function lockedMinutes(ProjectRef $project): int;

    /**
     * The minutes logged on the project, by anyone: not in the trash, not on a
     * task in the trash, and no running timer.
     */
    public function usedMinutes(ProjectRef $project, bool $billableOnly): int;

    /**
     * The budgets of every project the person sees that has one, the archived
     * ones too, with the time logged on each, in two reads whatever their number.
     *
     * @return list<BudgetSums> in no order
     */
    public function seenBudgets(): array;

    /**
     * The sum of the estimates of the project's tasks not in the trash.
     */
    public function estimateMinutes(ProjectRef $project): int;

    public function add(ProjectBudgetChange $change): void;

    public function remove(ProjectBudgetChange $change): void;
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Timesheet\Domain\BudgetCounting;
use Foresi\Timesheet\Domain\ProjectTimeSetting;
use Foresi\Work\Contract\ProjectRef;
use Foresi\Work\Contract\RecordedWork;

/**
 * The time budgets of the projects the person sees, side by side (ADR 0067):
 * Harvest's Project Budget report. Used is the project's own counting, as on
 * its page; what is left is approved work not logged yet, so the moment time
 * is logged it leaves the budget and is unbilled time instead. Budgets are
 * internal to the organisation: a guest has none. With rates, each project
 * carries the rate invoicing would take for hours nobody logged yet
 * (TimeRates::projectRates()); whoever shows the money decides who may see
 * rates. Computed on read; nothing is stored.
 */
final readonly class RemainingBudgets
{
    public function __construct(
        private ProjectBudgetStore $budgets,
        private ProjectTimeSettingStore $settings,
        private RecordedWork $work,
        private TimeRates $rates,
    ) {
    }

    /**
     * Every budget the person sees, by the project's name.
     *
     * @return list<RemainingBudget>
     */
    public function all(bool $withRates): array
    {
        if (!$this->work->canSeeInternal()) {
            return [];
        }
        $sums = $this->budgets->seenBudgets();
        if ([] === $sums) {
            return [];
        }
        $ids = array_map(static fn (BudgetSums $sum): string => $sum->projectId, $sums);
        $projects = $this->work->findMany($ids);
        $settings = $this->settings->settingsOf(array_values($projects));
        $rates = $withRates ? $this->rates->projectRates($ids) : [];
        $rows = [];
        foreach ($sums as $sum) {
            $project = $projects[$sum->projectId] ?? null;
            if (!$project instanceof ProjectRef) {
                continue;
            }
            $setting = $settings[$sum->projectId] ?? null;
            $counting = $setting instanceof ProjectTimeSetting ? $setting->budgetCounting() : BudgetCounting::All;
            $client = $project->client();
            $rows[] = new RemainingBudget(
                $project->id(),
                $project->name(),
                $client?->id(),
                $client?->displayName(),
                $project->isArchived(),
                $counting,
                $sum->budgetMinutes,
                BudgetCounting::Billable === $counting ? $sum->billableMinutes : $sum->allMinutes,
                $rates[$sum->projectId] ?? null,
            );
        }
        usort($rows, static function (RemainingBudget $a, RemainingBudget $b): int {
            $byName = strnatcasecmp($a->projectName, $b->projectName);

            return 0 === $byName ? strcmp($a->projectId, $b->projectId) : $byName;
        });

        return $rows;
    }
}

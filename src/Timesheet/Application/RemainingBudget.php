<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Domain\BudgetCounting;

/**
 * A project's time budget across the projects (ADR 0067): its budget, the
 * time that used it by the project's counting, what is left (negative over
 * budget) and, for whoever may see rates, the rate of the project and what
 * the hours left are worth at it. Over budget, nothing is left to invoice.
 */
final readonly class RemainingBudget
{
    public function __construct(
        public string $projectId,
        public string $projectName,
        public ?string $clientId,
        public ?string $clientName,
        public bool $archived,
        public BudgetCounting $counting,
        public int $budgetMinutes,
        public int $usedMinutes,
        public ?Money $rate,
    ) {
    }

    public function leftMinutes(): int
    {
        return $this->budgetMinutes - $this->usedMinutes;
    }

    public function isOver(): bool
    {
        return $this->usedMinutes > $this->budgetMinutes;
    }

    /**
     * How much of the budget is used, in whole percent; null for a budget of nothing.
     */
    public function usedPercent(): ?int
    {
        return $this->budgetMinutes > 0 ? (int) round($this->usedMinutes * 100 / $this->budgetMinutes) : null;
    }

    /**
     * The hours left at the rate, rounded to a hundredth as an invoice bills
     * them; zero over budget, never less; null without a rate.
     */
    public function leftAmount(): ?Money
    {
        return $this->rate?->multipliedBy(BillableHours::decimal(max(0, $this->leftMinutes())));
    }
}

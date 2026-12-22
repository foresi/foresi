<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Api\JsonValues;
use Foresi\Shared\Infrastructure\Operation\InvalidInput;
use Foresi\Timesheet\Application\RemainingBudget;
use Foresi\Timesheet\Application\RemainingBudgets;
use Foresi\Work\Contract\WorkApi;

/**
 * The time budgets of the projects side by side (ADR 0067), as GET
 * /api/v1/project-budgets and foresi_list_project_budgets answer them: read
 * with projects:read, as one project's budget is. The rate and what the hours
 * left are worth tell the rates, so they are there only for an owner whose
 * token has hourly_rates:read; anyone else reads the hours.
 */
final readonly class ProjectBudgetListApi
{
    public function __construct(
        private RemainingBudgets $budgets,
        private OwnerCheck $owner,
        private ScopeGuard $scopes,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidInput for an id that cannot be read
     */
    public function of(?string $clientId, ?string $projectId, bool $archived, bool $over): array
    {
        $this->scopes->require(WorkApi::READ_SCOPE);
        foreach (['client_id' => $clientId, 'project_id' => $projectId] as $wire => $id) {
            if (null !== $id && !Id::isValid($id)) {
                throw new InvalidInput($wire, 'must be an id.');
            }
        }
        $money = $this->owner->isOwner() && $this->scopes->allows('hourly_rates:read');
        $budgets = array_values(array_filter(
            $this->budgets->all($money),
            static fn (RemainingBudget $budget): bool => (null === $clientId || $budget->clientId === $clientId)
                && (null === $projectId || $budget->projectId === $projectId)
                && ($archived || !$budget->archived)
                && (!$over || $budget->isOver()),
        ));
        $totals = [];
        foreach ($budgets as $budget) {
            $amount = $budget->leftAmount();
            if ($amount instanceof Money) {
                $code = $amount->currency()->code();
                $totals[$code] = isset($totals[$code]) ? $totals[$code]->plus($amount) : $amount;
            }
        }
        ksort($totals);
        $sum = static fn (\Closure $minutes): int => array_sum(array_map($minutes, $budgets));
        $total = [
            'minutes' => $sum(static fn (RemainingBudget $budget): int => $budget->budgetMinutes),
            'used_minutes' => $sum(static fn (RemainingBudget $budget): int => $budget->usedMinutes),
            'left_minutes' => $sum(static fn (RemainingBudget $budget): int => $budget->leftMinutes()),
        ];

        return [
            'projects' => array_map(fn (RemainingBudget $budget): array => $this->budget($budget, $money), $budgets),
            'total' => [
                'hours' => self::hours($total['minutes']),
                'used_hours' => self::hours($total['used_minutes']),
                'left_hours' => self::hours($total['left_minutes']),
                ...$total,
            ] + ($money ? ['left_amounts' => array_values(array_map(JsonValues::money(...), $totals))] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function budget(RemainingBudget $budget, bool $money): array
    {
        $amount = $budget->leftAmount();

        return [
            'project_id' => $budget->projectId,
            'project_name' => $budget->projectName,
            'client_id' => $budget->clientId,
            'client_name' => $budget->clientName,
            'archived' => $budget->archived,
            'counting' => $budget->counting->value,
            'hours' => self::hours($budget->budgetMinutes),
            'used_hours' => self::hours($budget->usedMinutes),
            'left_hours' => self::hours($budget->leftMinutes()),
            'minutes' => $budget->budgetMinutes,
            'used_minutes' => $budget->usedMinutes,
            'left_minutes' => $budget->leftMinutes(),
            'used_percent' => $budget->usedPercent(),
            'over_budget' => $budget->isOver(),
        ] + ($money ? [
            'rate' => $budget->rate instanceof Money ? JsonValues::money($budget->rate) : null,
            'left_amount' => $amount instanceof Money ? JsonValues::money($amount) : null,
        ] : []);
    }

    private static function hours(int $minutes): float
    {
        return round($minutes / 60, 2);
    }
}

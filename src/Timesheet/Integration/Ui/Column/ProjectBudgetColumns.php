<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Ui\Column;

use Foresi\Shared\Application\Format\MoneyText;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Timesheet\Application\RemainingBudget;
use Foresi\Timesheet\Application\View\ProjectBudgetLists;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the budgets of the projects (ADR 0067), as Harvest's Project Budget report
 * has them: the project and its client, the budget, the time that used it, what is left and
 * how much is used, over budget in the warning tone; for an owner (MONEY in the context) the
 * project's rate and what is left at it. Which time uses the budget and whether the project
 * is archived can be added.
 */
final readonly class ProjectBudgetColumns implements DataSource
{
    public const string LIST = ProjectBudgetLists::KEY;
    /** In the list's context when the money is shown: only an owner sees rates (ADR 0057). */
    public const string MONEY = 'money';

    public function __construct(private TranslatorInterface $translator, private MoneyText $money)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'timesheet.budgets.column.'.$key;
        $money = static fn (array $context): bool => true === ($context[self::MONEY] ?? false);
        $project = static fn (RemainingBudget $budget): string => $budget->projectName;
        $client = static fn (RemainingBudget $budget): ?string => $budget->clientName;
        $state = static fn (RemainingBudget $budget): string => $budget->isOver() ? 'over' : 'within';
        $percent = static fn (RemainingBudget $budget): ?string => null === $budget->usedPercent() ? null : $budget->usedPercent().' %';

        return [
            new Attribute('project', $label('project'), AttributeType::Text, $project, defaultVisible: true, defaultPosition: 10, cell: $project, locked: true, truncate: true),
            new Attribute('client', $label('client'), AttributeType::Text, $client, defaultVisible: true, defaultPosition: 20, cell: $client, phone: false, truncate: true),
            new Attribute('budget', $label('budget'), AttributeType::Number, static fn (RemainingBudget $budget): int => $budget->budgetMinutes, defaultVisible: true, defaultPosition: 30, cell: fn (RemainingBudget $budget): string => $this->hours($budget->budgetMinutes), phone: false),
            new Attribute('used', $label('used'), AttributeType::Number, static fn (RemainingBudget $budget): int => $budget->usedMinutes, defaultVisible: true, defaultPosition: 40, cell: fn (RemainingBudget $budget): string => $this->hours($budget->usedMinutes), phone: false),
            new Attribute('left', $label('left'), AttributeType::Number, static fn (RemainingBudget $budget): int => $budget->leftMinutes(), defaultVisible: true, defaultPosition: 50, cell: fn (RemainingBudget $budget): string => $this->hours($budget->leftMinutes())),
            new Attribute('used_percent', $label('used_percent'), AttributeType::Number, static fn (RemainingBudget $budget): ?int => $budget->usedPercent(), defaultVisible: true, defaultPosition: 60, cell: $percent, phone: false),
            new Attribute('state', $label('state'), AttributeType::Enum, $state, defaultVisible: true, defaultPosition: 70, options: ['within' => 'timesheet.budgets.state.within', 'over' => 'timesheet.budgets.state.over'], phone: false, tones: ['within' => 'green', 'over' => 'amber']),
            new Attribute('rate', $label('rate'), AttributeType::Money, static fn (RemainingBudget $budget): ?Money => $budget->rate, defaultVisible: true, defaultPosition: 80, cell: fn (RemainingBudget $budget): string => $budget->rate instanceof Money ? $this->money->shown($budget->rate) : $this->translator->trans('timesheet.budgets.no_rate'), phone: false, available: $money),
            new Attribute('left_amount', $label('left_amount'), AttributeType::Money, static fn (RemainingBudget $budget): ?Money => $budget->leftAmount(), defaultVisible: true, defaultPosition: 90, cell: fn (RemainingBudget $budget): string => $this->amount($budget), available: $money),
            new Attribute('counting', $label('counting'), AttributeType::Enum, static fn (RemainingBudget $budget): string => $budget->counting->value, defaultPosition: 100, options: ['all' => 'timesheet.budgets.counting.all', 'billable' => 'timesheet.budgets.counting.billable'], phone: false),
            new Attribute('archived', $label('archived'), AttributeType::Boolean, static fn (RemainingBudget $budget): bool => $budget->archived, defaultPosition: 110, phone: false),
        ];
    }

    /**
     * Minutes as hours to a hundredth, such as "50 h" or "-2,5 h".
     */
    public function hours(int $minutes): string
    {
        return $this->translator->trans('timesheet.budget.hours', ['hours' => round($minutes / 60, 2)]);
    }

    private function amount(RemainingBudget $budget): string
    {
        $amount = $budget->leftAmount();

        return $amount instanceof Money ? $this->money->shown($amount) : $this->translator->trans('timesheet.budgets.no_rate');
    }
}

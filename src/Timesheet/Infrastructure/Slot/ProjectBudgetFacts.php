<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Slot;

use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Timesheet\Application\BudgetChangeRow;
use Foresi\Timesheet\Application\ProjectBudget;
use Foresi\Timesheet\Application\ProjectBudgetReads;
use Foresi\Timesheet\Application\View\BudgetChangeLists;
use Foresi\Timesheet\Infrastructure\Column\BudgetChangeColumns;
use Foresi\Timesheet\Infrastructure\Controller\ProjectBudgetController;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Application\ProjectRow;
use Foresi\Work\Application\WorkQueries;
use Foresi\Work\Application\WorkVisibility;
use Foresi\Work\Contract\ProjectSlots;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The time budget on a project's page: "Budget 8 h · used 2.5 h · left 5.5 h"
 * under the header for whoever sees the project, over budget in the warning
 * style and never blocking (Harvest), and the Budget tab with the change log
 * for the people of the organisation, whose notes a guest never sees. The change log is a list
 * with views (docs/design/list-pages.md, rule 10) under the "budget" list slot of the project's
 * page, apart from the project's tasks; its forms go through ProjectBudgetController::list().
 */
final readonly class ProjectBudgetFacts implements SlotProvider
{
    public const string KEY = 'budget';
    public const string FACT_TEMPLATE = '@Timesheet/projects/_budget_fact.html.twig';
    public const string SECTION_TEMPLATE = '@Timesheet/projects/_budget_section.html.twig';
    /** The list slot of the change log on the project's page, whose first table is the tasks. */
    public const string SLOT = 'budget';

    /** After the deal of the project. */
    private const int FACT_WEIGHT = 20;

    /** After the activities. */
    private const int SECTION_WEIGHT = 20;

    public function __construct(
        private ProjectBudgetReads $budgets,
        private WorkQueries $queries,
        private WorkVisibility $visibility,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private BudgetChangeLists $lists,
        private BudgetChangeColumns $columns,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private RequestStack $requests,
    ) {
    }

    public function items(string $slot, array $context): iterable
    {
        $projectId = $context['projectId'] ?? null;
        if (!\is_string($projectId) || !\in_array($slot, [ProjectSlots::HEADER_FACTS, ProjectSlots::SECTIONS], true)) {
            return [];
        }
        if (ProjectSlots::SECTIONS === $slot) {
            return $this->section($projectId);
        }
        $budget = $this->budgets->find($projectId);
        if (!$budget instanceof ProjectBudget || !$budget->hasBudget()) {
            return [];
        }

        return [new SlotItem(self::FACT_TEMPLATE, ['budget' => $this->hours($budget)], self::FACT_WEIGHT)];
    }

    /**
     * @return list<SlotItem>
     */
    private function section(string $projectId): array
    {
        if (!$this->visibility->canSeeInternal()) {
            return [];
        }
        $budget = $this->budgets->find($projectId);
        $project = $this->queries->project($projectId)?->row;
        if (!$budget instanceof ProjectBudget || !$project instanceof ProjectRow) {
            return [];
        }
        $editable = $this->visibility->canManage() && !$project->archived;

        return [new SlotItem(self::SECTION_TEMPLATE, [
            'key' => self::KEY,
            'label' => $this->translator->trans('timesheet.budget.tab'),
            'budget' => $this->hours($budget),
            'editable' => $editable,
            'addHref' => $this->urls->generate(ProjectBudgetController::NEW_ROUTE, ['id' => $projectId]),
            'countingHref' => $this->urls->generate(ProjectBudgetController::COUNTING_ROUTE, ['id' => $projectId]),
            // The change log is shown on the Budget tab alone; the other tabs only name the section.
            'changes' => self::KEY === $this->requests->getCurrentRequest()?->query->getString('tab') ? $this->changes($projectId, $budget->changes ?? [], $editable) : null,
        ], self::SECTION_WEIGHT)];
    }

    /**
     * The change log as a list with views, its forms going to the redirect of its slot.
     *
     * @param list<BudgetChangeRow> $changes the latest first
     *
     * @return array<string, mixed>
     */
    private function changes(string $projectId, array $changes, bool $editable): array
    {
        $slot = ListSlot::named(self::SLOT, $this->requests->getCurrentRequest()?->query->all() ?? []);
        $list = $this->lists->list();
        $valueOf = static fn (BudgetChangeRow $change, string $field): mixed => match ($field) {
            BudgetChangeLists::EFFECTIVE_ON => $change->effectiveOn,
            BudgetChangeLists::NOTE => $change->note,
            BudgetChangeLists::FROM_ACTIVITY => null !== $change->sourceActivityId,
            BudgetChangeLists::AUTHOR => $change->authorName ?? '',
            default => null,
        };
        $page = $this->listTable->of($slot, $list, BudgetChangeColumns::LIST, ProjectController::PROJECT_ROUTE, 'budget-changes', $changes, fn (BudgetChangeRow $change, WorkingState $working): array => $this->row($projectId, $change, $editable, $working), $valueOf, static fn (BudgetChangeRow $change): string => $change->note.' '.($change->authorName ?? ''), $this->translator->trans('timesheet.budget.search'), parameters: ['id' => $projectId, 'tab' => self::KEY]);

        // The project's page knows nothing of this list: its forms, the builder's Apply among them, go
        // to the change log's own address, which leads back to the page (ProjectBudgetController::list()).
        return ['action' => $this->urls->generate(ProjectBudgetController::LIST_ROUTE, ['id' => $projectId])] + $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $projectId, BudgetChangeRow $change, bool $editable, WorkingState $working): array
    {
        $hours = $this->columns->hours($change);

        return [
            'id' => $change->id,
            'label' => $hours,
            'cells' => $working->display->cells($change),
            'actions' => $editable ? [[
                'label' => $this->translator->trans('timesheet.budget.remove'),
                'href' => $this->urls->generate(ProjectBudgetController::REMOVE_ROUTE, ['id' => $projectId, 'changeId' => $change->id]),
                'method' => 'POST',
                'icon' => 'trash-2',
                'confirm' => [
                    'title' => $this->translator->trans('timesheet.budget.remove_confirm.title', ['hours' => $hours]),
                    'text' => $this->translator->trans('timesheet.budget.remove_confirm.text'),
                    'accept' => $this->translator->trans('timesheet.budget.remove'),
                    'cancel' => $this->translator->trans('work.cancel'),
                    'tone' => 'danger',
                ],
            ]] : [],
        ];
    }

    /**
     * @return array{budget: float|null, used: float, left: float|null, estimate: float, over: bool, counting: string}
     */
    private function hours(ProjectBudget $budget): array
    {
        $hours = static fn (?int $minutes): ?float => null === $minutes ? null : round($minutes / 60, 2);

        return [
            'budget' => $hours($budget->budgetMinutes),
            'used' => (float) $hours($budget->usedMinutes),
            'left' => $hours($budget->leftMinutes()),
            'estimate' => (float) $hours($budget->estimateMinutes),
            'over' => $budget->isOver(),
            'counting' => $budget->counting->value,
        ];
    }
}

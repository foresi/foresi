<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Ui\Controller;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Shared\Application\Format\MoneyText;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Timesheet\Application\RemainingBudget;
use Foresi\Timesheet\Application\RemainingBudgets;
use Foresi\Timesheet\Application\View\ProjectBudgetLists;
use Foresi\Timesheet\Integration\Ui\Column\ProjectBudgetColumns;
use Foresi\Timesheet\Integration\Ui\Slot\ProjectBudgetFacts;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Contract\WorkScreens;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The third view of time, "Rozpočty": the time budgets of the projects side by side (ADR 0067),
 * as Harvest's Project Budget report sits next to its Uninvoiced report. A list with views
 * (docs/design/list-pages.md): All (not archived), Over budget and Archived; per project the
 * budget, the time that used it by the project's counting, what is left (negative over budget)
 * and how much is used; for an owner the project's rate and what is left at it, with the sums.
 * A row opens the project's Budget tab, where the budget is changed: the list has no actions
 * of its own. Budgets are internal to the organisation: a guest sees none.
 */
final class TimeBudgetsController extends AbstractController
{
    public const string ROUTE = 'app_time_budgets';
    /** Where a cash-flow item of a remaining budget leads: the project's Budget tab. */
    public const string PROJECT_ROUTE = 'app_time_budget';

    public function __construct(
        private readonly RemainingBudgets $budgets,
        private readonly ProjectBudgetLists $lists,
        private readonly ProjectBudgetColumns $columns,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
        private readonly OwnerCheck $owner,
        private readonly MoneyText $money,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/time/budgets', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        // Only an owner sees rates, so only an owner sees what the hours left are worth (ADR 0057).
        $owner = $this->owner->isOwner();
        $records = $this->budgets->all($owner);
        $valueOf = static fn (RemainingBudget $budget, string $field): mixed => match ($field) {
            ProjectBudgetLists::PROJECT => $budget->projectName,
            ProjectBudgetLists::CLIENT => $budget->clientName ?? '',
            ProjectBudgetLists::LEFT => round($budget->leftMinutes() / 60, 2),
            ProjectBudgetLists::OVER => $budget->isOver(),
            ProjectBudgetLists::ARCHIVED => $budget->archived,
            default => null,
        };
        $page = $this->listTable->of($slot, $list, ProjectBudgetColumns::LIST, self::ROUTE, 'budgets', $records, $this->row(...), $valueOf, static fn (RemainingBudget $budget): string => $budget->projectName.' '.($budget->clientName ?? ''), $this->translator->trans('timesheet.budgets.search'), hidden: ProjectBudgetLists::ARCHIVED, context: static fn (): array => [ProjectBudgetColumns::MONEY => $owner]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $page->table['rows'];

        return $this->render('@Timesheet/time/budgets.html.twig', [
            'budgets' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'totals' => [] === $rows ? [] : $this->totals($records, $rows, $owner),
        ]);
    }

    /**
     * The Budget tab of a project, where a cash-flow item of its remaining budget leads.
     */
    #[Route('/time/budgets/{id}', name: self::PROJECT_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function project(string $id): RedirectResponse
    {
        return $this->redirectToRoute(WorkScreens::PROJECT, ['id' => $id, 'tab' => ProjectBudgetFacts::KEY]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(RemainingBudget $budget, WorkingState $working): array
    {
        return [
            'id' => $budget->projectId,
            'label' => $budget->projectName,
            'secondary' => $budget->clientName,
            'href' => $this->generateUrl(WorkScreens::PROJECT, ['id' => $budget->projectId, 'tab' => ProjectBudgetFacts::KEY]),
            'cells' => $working->display->cells($budget),
        ];
    }

    /**
     * What the rows shown add up to, under their columns: the hours, and the money per currency, never converted.
     *
     * @param list<RemainingBudget>      $records
     * @param list<array<string, mixed>> $rows    those the list shows
     *
     * @return array<string, string>
     */
    private function totals(array $records, array $rows, bool $owner): array
    {
        $shown = array_column($rows, 'id', 'id');
        $budget = 0;
        $used = 0;
        $left = 0;
        /** @var array<string, Money> $amounts */
        $amounts = [];
        foreach ($records as $record) {
            if (!isset($shown[$record->projectId])) {
                continue;
            }
            $budget += $record->budgetMinutes;
            $used += $record->usedMinutes;
            $left += $record->leftMinutes();
            $amount = $record->leftAmount();
            if ($amount instanceof Money) {
                $code = $amount->currency()->code();
                $amounts[$code] = isset($amounts[$code]) ? $amounts[$code]->plus($amount) : $amount;
            }
        }
        ksort($amounts);
        $totals = ['budget' => $this->columns->hours($budget), 'used' => $this->columns->hours($used), 'left' => $this->columns->hours($left)];
        if ($owner && [] !== $amounts) {
            $totals['left_amount'] = implode(' · ', array_map($this->money->shown(...), array_values($amounts)));
        }

        return $totals;
    }
}

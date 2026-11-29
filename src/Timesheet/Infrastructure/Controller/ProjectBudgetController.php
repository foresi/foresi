<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Controller;

use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Timesheet\Application\BudgetHours;
use Foresi\Timesheet\Application\ProjectBudgetReads;
use Foresi\Timesheet\Application\ProjectBudgets;
use Foresi\Timesheet\Application\TimeRefused;
use Foresi\Timesheet\Application\View\BudgetChangeLists;
use Foresi\Timesheet\Domain\BudgetCounting;
use Foresi\Timesheet\Infrastructure\Slot\ProjectBudgetFacts;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Application\ProjectRow;
use Foresi\Work\Application\WorkQueries;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Application\WorkVisibility;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dialogs of a project's Budget tab: a new change, which time counts, and
 * removing a wrong change. Each goes back to the Budget tab.
 */
final class ProjectBudgetController extends AbstractController
{
    public const string NEW_ROUTE = 'app_project_budget_change_new';
    public const string COUNTING_ROUTE = 'app_project_budget_counting';
    public const string REMOVE_ROUTE = 'app_project_budget_change_remove';
    public const string TOKEN = 'work_project_budget';
    public const string LIST_ROUTE = 'app_project_budget_changes';

    public function __construct(
        private readonly ProjectBudgets $budgets,
        private readonly ProjectBudgetReads $reads,
        private readonly WorkQueries $queries,
        private readonly WorkVisibility $visibility,
        private readonly InstanceClock $clock,
        private readonly TranslatorInterface $translator,
        private readonly BudgetChangeLists $lists,
        /** @var ListTables<WorkingState> */
        private readonly ListTables $listTable,
    ) {
    }

    /**
     * Where the forms of the change log go, its search, its columns and its builder's Apply: back
     * to the project's Budget tab with the log's state under its list slot, the rows of an Apply
     * read into its working filter (spec D11).
     */
    #[Route('/projects/{id}/budget/changes', name: self::LIST_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function list(string $id, Request $request): RedirectResponse
    {
        if (!$this->visibility->canSeeInternal()) {
            throw new NotFoundHttpException();
        }
        $page = $request->query->all();
        $query = $this->listTable->built(ListSlot::named(ProjectBudgetFacts::SLOT, $page), $this->lists->list()) ?? $page;

        return $this->redirectToRoute(ProjectController::PROJECT_ROUTE, ['id' => $id, 'tab' => ProjectBudgetFacts::KEY] + $query, Response::HTTP_SEE_OTHER);
    }

    #[Route('/projects/{id}/budget/changes/new', name: self::NEW_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function new(string $id, Request $request): Response
    {
        $project = $this->editable($id);
        $values = ['hours' => '', 'effectiveOn' => $this->clock->today()->format('Y-m-d'), 'note' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = [
                'hours' => trim($request->request->getString('hours')),
                'effectiveOn' => trim($request->request->getString('effectiveOn')),
                'note' => trim($request->request->getString('note')),
            ];
            $minutes = BudgetHours::minutes($values['hours']);
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $values['effectiveOn']);
            if (!$day instanceof \DateTimeImmutable || $day->format('Y-m-d') !== $values['effectiveOn'] || $day < new \DateTimeImmutable('1900-01-01')) {
                $errors['effectiveOn'] = $this->translator->trans('timesheet.refused.date');
                $day = null;
            }
            if (null === $minutes) {
                $errors['hours'] = $this->translator->trans('timesheet.refused.hours_invalid');
            } elseif ($day instanceof \DateTimeImmutable) {
                try {
                    $this->budgets->add($id, $minutes, $day, $values['note']);
                    $this->addFlash('success', $this->translator->trans('timesheet.budget.added'));

                    return $this->back($id);
                } catch (TimeRefused|WorkRefused $refused) {
                    $this->notFoundIfUnknown($refused);
                    $errors[match ($refused->reason) {
                        'hours_invalid', 'hours_zero' => 'hours',
                        'budget_note' => 'note',
                        default => 'form',
                    }] = $this->translator->trans(TimeRefused::translationKey($refused));
                }
            }
        }

        return $this->render('@Timesheet/projects/budget_change_new.html.twig', [
            'project' => $project,
            'values' => $values,
            'errors' => $errors,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/projects/{id}/budget/counting', name: self::COUNTING_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function counting(string $id, Request $request): Response
    {
        $project = $this->editable($id);
        $counting = $this->reads->counting($id);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $chosen = BudgetCounting::tryFrom($request->request->getString('counting'));
            if (!$chosen instanceof BudgetCounting) {
                $errors['counting'] = $this->translator->trans('timesheet.refused.budget_counting');
            } else {
                try {
                    $this->budgets->count($id, $chosen);
                    $this->addFlash('success', $this->translator->trans('timesheet.budget.counting.saved'));

                    return $this->back($id);
                } catch (TimeRefused|WorkRefused $refused) {
                    $this->notFoundIfUnknown($refused);
                    $errors['form'] = $this->translator->trans(TimeRefused::translationKey($refused));
                }
            }
        }

        return $this->render('@Timesheet/projects/budget_counting.html.twig', [
            'project' => $project,
            'counting' => $counting->value,
            'options' => [
                ['value' => BudgetCounting::All->value, 'label' => $this->translator->trans('timesheet.budget.counting.all'), 'text' => $this->translator->trans('timesheet.budget.counting.all_help')],
                ['value' => BudgetCounting::Billable->value, 'label' => $this->translator->trans('timesheet.budget.counting.billable'), 'text' => $this->translator->trans('timesheet.budget.counting.billable_help')],
            ],
            'errors' => $errors,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/projects/{id}/budget/changes/{changeId}/remove', name: self::REMOVE_ROUTE, requirements: ['id' => Requirement::UUID_V7, 'changeId' => Requirement::UUID_V7], methods: ['POST'])]
    public function remove(string $id, string $changeId, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        try {
            $this->budgets->remove($id, $changeId);
            $this->addFlash('success', $this->translator->trans('timesheet.budget.removed'));
        } catch (TimeRefused|WorkRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans(TimeRefused::translationKey($refused)));
        }

        return $this->back($id);
    }

    /**
     * A project the person may change the budget of: of the organisation's people, not archived.
     */
    private function editable(string $id): ProjectRow
    {
        $project = $this->queries->project($id)->row ?? throw new NotFoundHttpException();
        if (!$this->visibility->canManage()) {
            throw new NotFoundHttpException();
        }
        if ($project->archived) {
            throw new NotFoundHttpException('The project is archived.');
        }

        return $project;
    }

    private function back(string $id): RedirectResponse
    {
        return $this->redirectToRoute(ProjectController::PROJECT_ROUTE, ['id' => $id, 'tab' => ProjectBudgetFacts::KEY], Response::HTTP_SEE_OTHER);
    }

    private function notFoundIfUnknown(TimeRefused|WorkRefused $refused): void
    {
        if ('unknown' === $refused->reason) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}

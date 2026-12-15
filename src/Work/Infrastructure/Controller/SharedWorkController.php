<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\Opens;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Application\SharedProject;
use Foresi\Work\Application\SharedTaskGroup;
use Foresi\Work\Application\TaskRow;
use Foresi\Work\Application\View\SharedProjectLists;
use Foresi\Work\Application\View\SharedTaskLists;
use Foresi\Work\Application\WorkQueries;
use Foresi\Work\Infrastructure\Column\SharedProjectColumns;
use Foresi\Work\Infrastructure\Column\SharedTaskColumns;
use Foresi\Work\Infrastructure\Column\SharedTaskRow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The start page of a guest, as the client home of Basecamp: the projects
 * shared with them first, all of each or only its sections, then the tasks
 * shared with them on their own, under the name of their project, which is
 * not a link when they do not see it. Both are lists with views
 * (docs/design/list-pages.md, rule 8), the tasks under their own slot. The staff
 * have the projects instead.
 */
#[OpenToGuest]
final class SharedWorkController extends AbstractController
{
    /** The guest home the dashboard sends a guest to. */
    public const string ROUTE = 'app_shared_with_me';
    private const array STATUS_TONES = ['open' => 'gray', 'active' => 'amber', 'done' => 'green', 'closed' => 'gray'];

    /** The list slot of the tasks, after the projects. */
    private const string TASKS = 'tasks';

    public function __construct(
        private readonly WorkQueries $queries,
        private readonly StaffCheck $staff,
        private readonly InstanceClock $clock,
        private readonly TranslatorInterface $translator,
        private readonly SharedProjectLists $projectLists,
        private readonly SharedTaskLists $taskLists,
        private readonly SharedProjectColumns $projectColumns,
        /** @var ListTables<WorkingState> */
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
    ) {
    }

    #[Route('/shared', name: self::ROUTE, methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if ($this->staff->isStaff()) {
            return $this->redirectToRoute(ProjectController::ROUTE);
        }
        $page = $request->query->all();
        $projectSlot = ListSlot::first($page, self::TASKS);
        $taskSlot = ListSlot::named(self::TASKS, $page);
        // The builder's rows (spec D11) become the working filter of their table, in the address.
        $built = $this->listTable->built($projectSlot, $this->projectLists->list()) ?? $this->listTable->built($taskSlot, $this->taskLists->list());
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $shared = $this->queries->sharedWithMe();
        $records = $this->taskRecords($shared->tasks);
        $tasks = [] === $records ? null : $this->tasks($taskSlot, $records);

        return $this->render('@Work/shared/index.html.twig', [
            'empty' => $shared->isEmpty(),
            'projectCount' => \count($shared->projects),
            'projects' => [] === $shared->projects ? null : $this->projects($projectSlot, $shared->projects),
            'tasks' => $tasks,
            'groups' => null === $tasks ? [] : $this->groups($records, $tasks['rows']),
        ]);
    }

    /**
     * @param list<SharedProject> $projects
     *
     * @return array<string, mixed>
     */
    private function projects(ListSlot $slot, array $projects): array
    {
        $list = $this->projectLists->list();
        $this->projectColumns->prime($projects);
        $valueOf = fn (SharedProject $shared, string $field): mixed => match ($field) {
            SharedProjectLists::NAME => $shared->project->name,
            SharedProjectLists::SHARED => $this->projectColumns->shared($shared),
            SharedProjectLists::OPEN => $shared->project->openTasks,
            SharedProjectLists::DUE => $shared->project->nearestDue,
            default => null,
        };
        $page = $this->listTable->of($slot, $list, SharedProjectColumns::LIST, self::ROUTE, 'shared-projects', $projects, $this->projectRow(...), $valueOf, fn (SharedProject $shared): string => $shared->project->name.' '.$this->projectColumns->shared($shared), $this->translator->trans('shared_with_me.search_projects'));

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * The tasks as one list, whose rows the page groups into a table per project.
     *
     * @param list<SharedTaskRow> $records
     *
     * @return array{rows: list<array<string, mixed>>, ...}
     */
    private function tasks(ListSlot $slot, array $records): array
    {
        $list = $this->taskLists->list();
        $valueOf = static fn (SharedTaskRow $row, string $field): mixed => match ($field) {
            SharedTaskLists::TITLE => $row->task->title,
            SharedTaskLists::PROJECT => $row->project,
            SharedTaskLists::STATUS => $row->task->statusName,
            SharedTaskLists::DUE => $row->task->dueOn,
            default => null,
        };
        $page = $this->listTable->of($slot, $list, SharedTaskColumns::LIST, self::ROUTE, 'shared-tasks', $records, $this->taskRow(...), $valueOf, static fn (SharedTaskRow $row): string => $row->task->title.' '.$row->project, $this->translator->trans('shared_with_me.search_tasks'));
        /** @var list<array<string, mixed>> $rows */
        $rows = $page->table['rows'];

        return ['rows' => $rows] + $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * @param list<SharedTaskGroup> $groups
     *
     * @return list<SharedTaskRow> project by project
     */
    private function taskRecords(array $groups): array
    {
        $records = [];
        foreach ($groups as $at => $group) {
            foreach ($group->tasks as $task) {
                $records[] = new SharedTaskRow($task, $at, $group->projectName, self::STATUS_TONES[$task->statusType->value], $this->due($task));
            }
        }

        return $records;
    }

    /**
     * The rows the list shows, a table per project that has one.
     *
     * @param list<SharedTaskRow>        $records
     * @param list<array<string, mixed>> $rows    those ListTable kept
     *
     * @return list<array{name: string, rows: list<array<string, mixed>>}>
     */
    private function groups(array $records, array $rows): array
    {
        $shown = array_column($rows, null, 'id');
        $groups = [];
        foreach ($records as $record) {
            $row = $shown[$record->task->id] ?? null;
            if (null !== $row) {
                $groups[$record->group] ??= ['name' => $record->project, 'rows' => []];
                $groups[$record->group]['rows'][] = $row;
            }
        }

        return array_values($groups);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectRow(SharedProject $shared, WorkingState $working): array
    {
        return [
            'id' => $shared->project->id,
            'href' => $this->generateUrl(ProjectController::PROJECT_ROUTE, ['id' => $shared->project->id]),
            // A project is a place to work in: it opens as a page (docs/design/overlays.md).
            'opens' => Opens::PAGE,
            'label' => $shared->project->name,
            'secondary' => [] === $shared->sections ? null : $this->projectColumns->shared($shared),
            'cells' => $working->display->cells($shared),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function taskRow(SharedTaskRow $row, WorkingState $working): array
    {
        return [
            'id' => $row->task->id,
            'href' => $this->generateUrl(TaskController::ROUTE, ['id' => $row->task->id]),
            'opens' => Opens::SHEET,
            'label' => $row->task->title,
            // A phone hides the column of the date: the line under the title says it, and lets a long title wrap.
            'secondary' => \is_array($row->due) ? $row->due['text'] : ($row->due ?? $this->translator->trans('work.my_tasks.group.no_date')),
            'cells' => $working->display->cells($row),
        ];
    }

    /**
     * The due date as the page shows it, red when an unfinished task is past it.
     *
     * @return array{text: string, tone: string}|string|null
     */
    private function due(TaskRow $task): array|string|null
    {
        if (!$task->dueOn instanceof \DateTimeImmutable) {
            return null;
        }
        $date = $task->dueOn->format($this->translator->trans('format.date'));

        return !$task->done && $task->dueOn->format('Y-m-d') < $this->clock->today()->format('Y-m-d')
            ? ['text' => $this->translator->trans('work.list.overdue', ['date' => $date]), 'tone' => 'red']
            : $date;
    }
}

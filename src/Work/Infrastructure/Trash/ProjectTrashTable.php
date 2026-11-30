<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Trash;

use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Application\ProjectTrash;
use Foresi\Work\Application\TrashedTask;
use Foresi\Work\Application\View\TrashedTaskLists;
use Foresi\Work\Contract\ProjectTrashSection;
use Foresi\Work\Infrastructure\Column\TrashedTaskColumns;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tasks in the trash of a project as a list with views (docs/design/list-pages.md, rule 10),
 * the first table of the page; a section of another module keeps its own under its key.
 */
final readonly class ProjectTrashTable
{
    public function __construct(
        private TrashedTaskLists $lists,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Where the builder's Apply (spec D11) leads; null when the request is none.
     *
     * @param list<ProjectTrashSection> $sections
     *
     * @return array<array-key, mixed>|null the page's whole query
     */
    public function built(Request $request, array $sections): ?array
    {
        return $this->listTable->built($this->slot($request, $sections), $this->lists->list());
    }

    /**
     * @param list<ProjectTrashSection> $sections
     *
     * @return array<string, mixed>
     */
    public function of(Request $request, ProjectTrash $trash, array $sections): array
    {
        $slot = $this->slot($request, $sections);
        $list = $this->lists->list();
        $projectId = $trash->project->id;
        $valueOf = static fn (TrashedTask $task, string $field): mixed => match ($field) {
            TrashedTaskLists::TITLE => $task->title,
            TrashedTaskLists::PARENT => $task->parentTitle,
            TrashedTaskLists::DELETED_BY => $task->deletedByName,
            TrashedTaskLists::DELETED_AT => $task->deletedAt,
            default => null,
        };
        $page = $this->listTable->of($slot, $list, TrashedTaskColumns::LIST, ProjectController::TRASH_ROUTE, 'trashed-tasks', $trash->tasks, fn (TrashedTask $task, WorkingState $working): array => $this->row($task, $projectId, $working), $valueOf, static fn (TrashedTask $task): string => $task->title.' '.$task->parentTitle.' '.$task->deletedByName, $this->translator->trans('work.trash.search'), parameters: ['id' => $projectId]);

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(TrashedTask $task, string $projectId, WorkingState $working): array
    {
        return [
            'id' => $task->id,
            'label' => $task->title,
            'secondary' => null === $task->parentTitle ? null : $this->translator->trans('work.trash.subtask_of', ['title' => $task->parentTitle]),
            'cells' => $working->display->cells($task),
            'actions' => $task->restorable ? [[
                'label' => $this->translator->trans('work.trash.restore'),
                'href' => $this->urls->generate('app_task_restore', ['id' => $task->id]),
                'method' => 'POST',
                'icon' => 'archive-restore',
                'fields' => ['from' => 'trash', 'project' => $projectId],
            ]] : [],
        ];
    }

    /**
     * @param list<ProjectTrashSection> $sections
     */
    private function slot(Request $request, array $sections): ListSlot
    {
        $others = array_filter($sections, static fn (ProjectTrashSection $section): bool => null !== $section->table);

        return ListSlot::first($request->query->all(), ...array_map(static fn (ProjectTrashSection $section): string => $section->key, array_values($others)));
    }
}

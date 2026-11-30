<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Trash;

use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Timesheet\Application\TimeQueries;
use Foresi\Timesheet\Application\TrashedTime;
use Foresi\Timesheet\Application\View\TrashedTimeLists;
use Foresi\Timesheet\Infrastructure\Column\TrashedTimeColumns;
use Foresi\Timesheet\Infrastructure\Controller\TimeController;
use Foresi\Timesheet\Infrastructure\Controller\TimeTrashController;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Ui\Format\DurationText;
use Foresi\Work\Contract\ProjectTrashSection;
use Foresi\Work\Contract\ProjectTrashSources;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The time deleted from a project, in its trash after the tasks: each entry
 * with its day, who logged it, how long and on which task, restored by its
 * button by whom may change it, once its task is out of the trash. It is a list
 * with views (docs/design/list-pages.md, rule 10) under its own list slot; its
 * forms go through TimeTrashController.
 */
final readonly class TimeTrash implements ProjectTrashSources
{
    /** The section, and its list slot on the page, whose first table is the tasks. */
    public const string KEY = 'time';

    public function __construct(
        private TimeQueries $time,
        private DurationText $duration,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private TrashedTimeLists $lists,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private RequestStack $requests,
    ) {
    }

    public function count(string $projectId): int
    {
        return $this->time->trashCount($projectId);
    }

    public function section(string $projectId): ?ProjectTrashSection
    {
        $trash = $this->time->trash($projectId);
        if ([] === $trash) {
            return null;
        }
        $slot = ListSlot::named(self::KEY, $this->requests->getCurrentRequest()?->query->all() ?? []);
        $list = $this->lists->list();
        $valueOf = static fn (TrashedTime $time, string $field): mixed => match ($field) {
            TrashedTimeLists::WORKED_ON => $time->workedOn,
            TrashedTimeLists::PERSON => $time->personName,
            TrashedTimeLists::TASK => $time->taskTitle,
            TrashedTimeLists::DELETED_BY => $time->deletedByName,
            TrashedTimeLists::DELETED_AT => $time->deletedAt,
            default => null,
        };
        $page = $this->listTable->of($slot, $list, TrashedTimeColumns::LIST, ProjectController::TRASH_ROUTE, 'trashed-time', $trash, fn (TrashedTime $time, WorkingState $working): array => $this->row($projectId, $time, $working), $valueOf, static fn (TrashedTime $time): string => $time->personName.' '.$time->taskTitle.' '.$time->deletedByName, $this->translator->trans('timesheet.time.trash.search'), parameters: ['id' => $projectId]);
        // The trash of a project knows nothing of this list: its forms, the builder's Apply among them, go
        // to the list's own address, which leads back to the trash (TimeTrashController).
        $table = ['action' => $this->urls->generate(TimeTrashController::ROUTE, ['id' => $projectId])] + $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));

        return new ProjectTrashSection(self::KEY, $this->translator->trans('timesheet.time.trash.section'), [], [], TimeController::TOKEN, 10, $table);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $projectId, TrashedTime $time, WorkingState $working): array
    {
        return [
            'id' => $time->id,
            'label' => $this->duration->shown($time->minutes).' · '.$time->workedOn->format($this->translator->trans('format.date')),
            'secondary' => $time->taskTitle,
            'cells' => $working->display->cells($time),
            'actions' => $time->restorable ? [[
                'label' => $this->translator->trans('work.trash.restore'),
                'href' => $this->urls->generate('app_time_restore', ['id' => $time->id]),
                'method' => 'POST',
                'icon' => 'archive-restore',
                'fields' => ['return' => $this->urls->generate(ProjectController::TRASH_ROUTE, ['id' => $projectId])],
            ]] : [],
        ];
    }
}

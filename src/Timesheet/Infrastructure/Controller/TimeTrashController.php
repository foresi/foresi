<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Controller;

use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Timesheet\Application\View\TrashedTimeLists;
use Foresi\Timesheet\Infrastructure\Trash\TimeTrash;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Where the forms of the time in the trash of a project go, its search, its columns and its
 * builder's Apply: back to the project's trash with the list's state under its slot, the rows of
 * an Apply read into its working filter (spec D11). It shows nothing itself.
 */
final class TimeTrashController extends AbstractController
{
    public const string ROUTE = 'app_project_trash_time';

    public function __construct(
        private readonly TrashedTimeLists $lists,
        /** @var ListTables<WorkingState> */
        private readonly ListTables $listTable,
    ) {
    }

    #[Route('/projects/{id}/trash/time', name: self::ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function __invoke(string $id, Request $request): RedirectResponse
    {
        $page = $request->query->all();
        $query = $this->listTable->built(ListSlot::named(TimeTrash::KEY, $page), $this->lists->list()) ?? $page;

        return $this->redirectToRoute(ProjectController::TRASH_ROUTE, ['id' => $id] + $query, Response::HTTP_SEE_OTHER);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Integration\Ui\Controller;

use Foresi\Meetings\Application\Api\ArchiveSeriesInput;
use Foresi\Meetings\Application\Api\CreateSeriesInput;
use Foresi\Meetings\Application\Api\UpdateSeriesInput;
use Foresi\Meetings\Application\MeetingPeople;
use Foresi\Meetings\Application\MeetingsRefused;
use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Application\SeriesReads;
use Foresi\Meetings\Application\SeriesView;
use Foresi\Meetings\Application\SeriesWrites;
use Foresi\Meetings\Application\View\SeriesLists;
use Foresi\Meetings\Domain\SeriesVisibility;
use Foresi\Meetings\Integration\Ui\Column\SeriesColumns;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Work\Contract\ProjectDirectory;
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
 * The meeting series the person sees: their name, visibility, members, number of
 * meetings and the last one. New series is in the page header and opens a
 * dialog; Edit and Archive are in the menu of a row, for the owners and the
 * members of the series. Without JavaScript the dialog is a page of its own.
 */
final class SeriesController extends AbstractController
{
    public const string ROUTE = 'app_meetings_series';

    public function __construct(
        private readonly SeriesReads $reads,
        private readonly SeriesWrites $writes,
        private readonly MeetingVisibility $visibility,
        private readonly MeetingPeople $people,
        private readonly ProjectDirectory $work,
        private readonly SeriesLists $lists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/meetings/series', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessStaff();
        // The address of the Archived tab before the series were a list with views.
        if ('1' === $request->query->getString('archived')) {
            return $this->redirectToRoute(self::ROUTE, ['view' => SeriesLists::ARCHIVED], Response::HTTP_MOVED_PERMANENTLY);
        }
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        // The builder's rows (spec D11) become the list's working filter, in its address.
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $valueOf = static fn (SeriesView $view, string $field): mixed => match ($field) {
            SeriesLists::NAME => $view->series->name(),
            SeriesLists::VISIBILITY => $view->series->visibility()->value,
            SeriesLists::MEETINGS => $view->meetings,
            SeriesLists::LAST => $view->lastHeldOn,
            SeriesLists::ARCHIVED => $view->series->isArchived(),
            default => null,
        };
        // Every series the person sees, the archived ones too: the list shows those only while a filter asks for them.
        $page = $this->listTable->of($slot, $list, SeriesColumns::LIST, self::ROUTE, 'meeting-series', $this->reads->views(true), $this->row(...), $valueOf, static fn (SeriesView $view): string => $view->series->name(), $this->translator->trans('meetings.series.search'), hidden: SeriesLists::ARCHIVED);

        return $this->render('@Meetings/series/index.html.twig', [
            'series' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'token' => MeetingController::TOKEN,
        ]);
    }

    #[Route('/meetings/series/new', name: 'app_meetings_series_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessStaff();
        if (!$request->isMethod('POST')) {
            // A new series is for its members (spec decision M3), the person creating it among them.
            return $this->form(null, ['name' => '', 'visibility' => SeriesVisibility::Members->value, 'agendaTemplate' => '', 'defaultProjectId' => '', 'members' => array_filter([$this->people->me()], static fn (?string $id): bool => null !== $id), 'defaults' => []], [], Response::HTTP_OK);
        }
        $this->checkToken($request);
        $values = $this->posted($request);
        try {
            $series = $this->writes->create(new CreateSeriesInput($values['name'], $values['visibility'], $values['agendaTemplate'], '' === $values['defaultProjectId'] ? null : $values['defaultProjectId'], $values['members'], $values['defaults']));
        } catch (MeetingsRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->form(null, $values, $this->errors($refused), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('meetings.series.flash.created', ['name' => $series->name()]));

        return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/meetings/series/{id}/edit', name: 'app_meetings_series_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $view = $this->view($id);
        $series = $view->series;
        if (!$request->isMethod('POST')) {
            return $this->form($view, [
                'name' => $series->name(),
                'visibility' => $series->visibility()->value,
                'agendaTemplate' => $series->agendaTemplate(),
                'defaultProjectId' => $series->defaultProjectId() ?? '',
                'members' => array_column($view->members, 'id'),
                'defaults' => array_column(array_filter($view->members, static fn (array $member): bool => $member['default_attendee']), 'id'),
            ], [], Response::HTTP_OK);
        }
        $this->checkToken($request);
        $values = $this->posted($request);
        try {
            $this->writes->update(new UpdateSeriesInput($id, $values['name'], $values['visibility'], $values['agendaTemplate'], '' === $values['defaultProjectId'] ? null : $values['defaultProjectId'], $values['members'], $values['defaults']));
        } catch (MeetingsRefused $refused) {
            $this->denyIfForbidden($refused);
            if (RefusalKind::Forbidden === $refused->kind()) {
                throw new AccessDeniedHttpException($refused->getMessage(), $refused);
            }

            return $this->form($view, $values, $this->errors($refused), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('meetings.series.flash.saved'));

        return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/meetings/series/{id}/archive', name: 'app_meetings_series_archive', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function archive(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        try {
            $series = $this->writes->archive(new ArchiveSeriesInput($id));
        } catch (MeetingsRefused $refused) {
            if (RefusalKind::Forbidden === $refused->kind()) {
                throw new AccessDeniedHttpException($refused->getMessage(), $refused);
            }
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
        $this->addFlash('success', $this->translator->trans('meetings.series.flash.archived', ['name' => $series->name()]));

        return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
    }

    /**
     * A series as a row: it opens its meetings; its menu has New meeting, Edit and Archive for
     * the owners and its members while it is not archived.
     *
     * @return array<string, mixed>
     */
    private function row(SeriesView $view, WorkingState $working): array
    {
        $series = $view->series;

        return [
            'id' => $series->id(),
            'label' => $series->name(),
            'href' => $this->generateUrl(MeetingController::ROUTE, ['f' => json_encode(['conditions' => [['field' => 'series', 'op' => 'is', 'value' => $series->id()]]], \JSON_THROW_ON_ERROR)]),
            'secondary' => $this->translator->trans('meetings.series.visibility.'.$series->visibility()->value),
            'cells' => $working->display->cells($view),
            'actions' => $view->changeable && !$series->isArchived() ? [
                ['label' => $this->translator->trans('meetings.meeting.new'), 'href' => $this->generateUrl('app_meetings_meeting_new', ['series' => $series->id()]), 'icon' => 'plus', 'dialog' => true],
                ['label' => $this->translator->trans('meetings.series.edit'), 'href' => $this->generateUrl('app_meetings_series_edit', ['id' => $series->id()]), 'icon' => 'pencil', 'dialog' => true],
                ['label' => $this->translator->trans('meetings.series.archive'), 'href' => $this->generateUrl('app_meetings_series_archive', ['id' => $series->id()]), 'method' => 'POST', 'icon' => 'archive'],
            ] : [],
        ];
    }

    private function view(string $id): SeriesView
    {
        try {
            $view = $this->reads->view($id);
        } catch (MeetingsRefused $refused) {
            $this->denyIfForbidden($refused);
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
        if (!$view->changeable) {
            throw new AccessDeniedHttpException('Only the owners and the members of a series change it.');
        }

        return $view;
    }

    /**
     * @param array<string, mixed>  $values
     * @param array<string, string> $errors
     */
    private function form(?SeriesView $view, array $values, array $errors, int $status): Response
    {
        $people = [];
        foreach ($this->people->staff() as $person) {
            $people[$person->membershipId] = $person->name;
        }
        foreach ($view->members ?? [] as $member) {
            $people[$member['id']] ??= $member['name'];
        }
        $projects = ['' => $this->translator->trans('meetings.series.no_project')];
        foreach ($this->work->all() as $project) {
            $projects[$project->id] = $project->name;
        }

        return $this->render('@Meetings/series/form.html.twig', [
            'series' => $view?->series,
            'action' => $view instanceof SeriesView ? $this->generateUrl('app_meetings_series_edit', ['id' => $view->series->id()]) : $this->generateUrl('app_meetings_series_new'),
            'values' => $values,
            'errors' => $errors,
            'people' => $people,
            'projects' => $projects,
            'visibilities' => array_combine(
                array_column(SeriesVisibility::cases(), 'value'),
                array_map(fn (SeriesVisibility $visibility): string => $this->translator->trans('meetings.series.visibility.'.$visibility->value), SeriesVisibility::cases()),
            ),
        ], new Response(status: $status));
    }

    /**
     * @return array{name: string, visibility: string, agendaTemplate: string, defaultProjectId: string, members: list<string>, defaults: list<string>}
     */
    private function posted(Request $request): array
    {
        return [
            'name' => trim($request->request->getString('name')),
            'visibility' => $request->request->getString('visibility'),
            'agendaTemplate' => str_replace("\r\n", "\n", $request->request->getString('agendaTemplate')),
            'defaultProjectId' => $request->request->getString('defaultProjectId'),
            'members' => array_values(array_filter($request->request->all('members'), \is_string(...))),
            'defaults' => array_values(array_filter($request->request->all('defaults'), \is_string(...))),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function errors(MeetingsRefused $refused): array
    {
        $field = match ($refused->field()) {
            'name', 'visibility', 'agendaTemplate', 'defaultProjectId' => $refused->field(),
            'memberIds' => 'members',
            default => 'name',
        };

        return [$field => $this->translator->trans('meetings.series.error.'.$refused->reason())];
    }

    private function denyUnlessStaff(): void
    {
        if (!$this->visibility->mayUse()) {
            throw new AccessDeniedHttpException('Only the owners and members of the organisation keep its meetings.');
        }
    }

    private function denyIfForbidden(MeetingsRefused $refused): void
    {
        if ('forbidden' === $refused->reason()) {
            throw new AccessDeniedHttpException($refused->getMessage(), $refused);
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(MeetingController::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}

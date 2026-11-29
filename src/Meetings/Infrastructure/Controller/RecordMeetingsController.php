<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Infrastructure\Controller;

use Foresi\Meetings\Application\MeetingReads;
use Foresi\Meetings\Application\MeetingsClock;
use Foresi\Meetings\Application\MeetingSearch;
use Foresi\Meetings\Application\MeetingTargets;
use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Domain\Meeting;
use Foresi\Meetings\Infrastructure\Screen\MeetingScreen;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The meetings about one record, shown inside another module's screen such as
 * a project's Meetings tab: the upcoming ones on top, the soonest first, the past
 * ones below, the latest first, as the record's activities are shown, and "New
 * meeting" in a dialog with the record linked. Only the meetings the person sees
 * are listed. Loaded by a Turbo frame it is that frame alone; otherwise a page.
 */
final class RecordMeetingsController extends AbstractController
{
    public const string ROUTE = 'app_meetings_for_record';

    public function __construct(
        private readonly MeetingReads $reads,
        private readonly MeetingTargets $targets,
        private readonly MeetingVisibility $visibility,
        private readonly MeetingsClock $clock,
        private readonly MeetingScreen $screen,
    ) {
    }

    #[Route('/meetings/for/{kind}/{id}', name: self::ROUTE, requirements: ['kind' => '[a-z0-9_-]{1,40}', 'id' => Requirement::UUID], methods: ['GET'])]
    public function forRecord(string $kind, string $id, Request $request): Response
    {
        if (!$this->visibility->mayUse()) {
            throw new AccessDeniedHttpException('Only the owners and members of the organisation keep its meetings.');
        }
        if (null === $this->targets->view($kind, $id)) {
            throw new NotFoundHttpException('No such record.');
        }
        $meetings = $this->reads->search(new MeetingSearch(linkKind: $kind, linkId: $id));
        $this->screen->prime($meetings);
        $today = $this->clock->today()->format('Y-m-d');
        $upcoming = [];
        $past = [];
        foreach ($meetings as $meeting) {
            if ($meeting->heldOn()->format('Y-m-d') >= $today) {
                array_unshift($upcoming, $this->item($meeting));
            } else {
                $past[] = $this->item($meeting);
            }
        }
        $frame = $request->headers->get('Turbo-Frame');

        return $this->render('@Meetings/meetings/for_record.html.twig', [
            'frame' => \is_string($frame) && 1 === preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $frame) ? $frame : null,
            'kind' => $kind,
            'id' => $id,
            'mayLink' => $this->targets->canLink($kind, $id),
            'upcoming' => $upcoming,
            'past' => $past,
        ]);
    }

    /**
     * @return array{id: string, url: string, title: string, when: string, series: string, attendees: string}
     */
    private function item(Meeting $meeting): array
    {
        return [
            'id' => $meeting->id(),
            'url' => $this->generateUrl(MeetingController::MEETING_ROUTE, ['id' => $meeting->id()]),
            'title' => $meeting->title(),
            'when' => $this->screen->when($meeting),
            'series' => $this->screen->series($meeting),
            'attendees' => $this->screen->attendees($meeting),
        ];
    }
}

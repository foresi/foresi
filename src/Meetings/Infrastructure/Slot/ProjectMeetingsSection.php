<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Infrastructure\Slot;

use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Infrastructure\Controller\RecordMeetingsController;
use Foresi\Meetings\Infrastructure\Target\ProjectMeetingTarget;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Foresi\Work\Contract\ProjectSlots;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Meetings tab of a project's page: the meetings about the project, loaded
 * by a lazy frame (RecordMeetingsController). Meetings are the staff's, so a
 * guest a project is shared with gets no such tab.
 */
final readonly class ProjectMeetingsSection implements SlotProvider
{
    public const string KEY = 'meetings';

    /** After the activities at 10, before the budget at 20. */
    private const int WEIGHT = 15;

    public function __construct(private UrlGeneratorInterface $urls, private TranslatorInterface $translator, private MeetingVisibility $visibility)
    {
    }

    public function items(string $slot, array $context): iterable
    {
        $projectId = $context['projectId'] ?? null;
        if (ProjectSlots::SECTIONS !== $slot || !\is_string($projectId) || !$this->visibility->mayUse()) {
            return [];
        }

        return [new SlotItem(data: [
            'key' => self::KEY,
            'label' => $this->translator->trans('meetings.meetings.title'),
            'href' => $this->urls->generate(RecordMeetingsController::ROUTE, ['kind' => ProjectMeetingTarget::KIND, 'id' => $projectId]),
        ], weight: self::WEIGHT)];
    }
}

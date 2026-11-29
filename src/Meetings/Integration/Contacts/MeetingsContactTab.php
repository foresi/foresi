<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Integration\Contacts;

use Foresi\Contacts\Contract\ContactTabs;
use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Infrastructure\Controller\RecordMeetingsController;
use Foresi\Meetings\Infrastructure\Target\ContactMeetingTarget;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Meetings tab of a contact: the meetings about the contact, such as a
 * client met or a person from outside who attended (RecordMeetingsController).
 * Meetings are the staff's, so a guest gets no such tab.
 */
final readonly class MeetingsContactTab implements SlotProvider
{
    public const string KEY = 'meetings';

    /** After the activities at 105, before the documents at 110. */
    private const int WEIGHT = 107;

    public function __construct(private UrlGeneratorInterface $urls, private TranslatorInterface $translator, private MeetingVisibility $visibility)
    {
    }

    public function items(string $slot, array $context): iterable
    {
        $contactId = $context['contactId'] ?? null;
        if (ContactTabs::SLOT !== $slot || !\is_string($contactId) || !$this->visibility->mayUse()) {
            return [];
        }

        return [new SlotItem(data: [
            'key' => self::KEY,
            'label' => $this->translator->trans('meetings.meetings.title'),
            'href' => $this->urls->generate(RecordMeetingsController::ROUTE, ['kind' => ContactMeetingTarget::KIND, 'id' => $contactId]),
        ], weight: self::WEIGHT)];
    }
}

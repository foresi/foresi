<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Integration\Deals\Ui;

use Foresi\Deals\Contract\SalesRecords;
use Foresi\Deals\Contract\SalesSlots;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Meetings\Integration\Ui\Controller\RecordMeetingsController;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Meetings section of a deal's page: the meetings about the deal, loaded
 * by a lazy frame (RecordMeetingsController), as Pipedrive and HubSpot show the
 * meetings of a deal. Meetings are the staff's, so a guest gets no such tab.
 */
final readonly class DealMeetingsSection implements SlotProvider
{
    public const string KEY = 'meetings';

    /** After the activities at 10, before the documents at 20. */
    private const int WEIGHT = 15;

    public function __construct(private UrlGeneratorInterface $urls, private TranslatorInterface $translator, private StaffCheck $staff)
    {
    }

    public function items(string $slot, array $context): iterable
    {
        $dealId = $context['dealId'] ?? null;
        if (SalesSlots::DEAL_SECTIONS !== $slot || !\is_string($dealId) || !$this->staff->isStaff()) {
            return [];
        }

        return [new SlotItem(data: [
            'key' => self::KEY,
            'label' => $this->translator->trans('meetings.meetings.title'),
            'href' => $this->urls->generate(RecordMeetingsController::ROUTE, ['kind' => SalesRecords::KIND, 'id' => $dealId]),
        ], weight: self::WEIGHT)];
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Slot;

use Foresi\Deals\Contract\SalesSlots;
use Foresi\Deals\Infrastructure\Controller\DealController;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The History tab of a deal's page: the audit history of the deal, loaded by a
 * lazy frame (DealController::history()).
 */
final readonly class DealHistorySection implements SlotProvider
{
    public const string KEY = 'history';

    /** After the sections of other modules, such as the activities at 10 and the documents at 20. */
    private const int WEIGHT = 90;

    public function __construct(private UrlGeneratorInterface $urls, private TranslatorInterface $translator)
    {
    }

    public function items(string $slot, array $context): iterable
    {
        $id = $context['dealId'] ?? null;
        if (SalesSlots::DEAL_SECTIONS !== $slot || !\is_string($id)) {
            return [];
        }

        return [new SlotItem(data: [
            'key' => self::KEY,
            'label' => $this->translator->trans('deals.deal.tab.history'),
            'href' => $this->urls->generate(DealController::HISTORY_ROUTE, ['id' => $id]),
        ], weight: self::WEIGHT)];
    }
}

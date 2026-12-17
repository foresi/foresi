<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Integration\Invoicing\Ui;

use Foresi\Invoicing\Contract\InvoicingSlots;
use Foresi\Margin\Application\RebillLinks;
use Foresi\Margin\Application\RebillLinkView;
use Foresi\Margin\Application\RebillPairings;
use Foresi\Margin\Domain\MarginRefused;
use Foresi\Margin\Integration\Ui\Screen\MarginScreen;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What Margin adds to the lines of Invoicing's screens: on a recurring invoice the cost a line rebills (a badge and
 * "Rebills…" in its row menu), on an issued invoice the occurrence of a cost a line is paired with (a badge, "Pair with
 * a cost…" and "Unpair" in its row menu). Each is data (InvoicingSlots): a badge or an alert, or a row action that
 * opens its dialog over the invoice. Nothing is offered to a person who may not work with the margin.
 */
final readonly class RebillPanel implements SlotProvider
{
    public function __construct(
        private RebillLinks $links,
        private RebillPairings $pairings,
        private MarginScreen $screen,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function items(string $slot, array $context): iterable
    {
        $lineId = $context['lineId'] ?? null;
        if (!\is_string($lineId)) {
            return [];
        }
        try {
            return match ($slot) {
                InvoicingSlots::RECURRING_LINE_BADGES => $this->linkBadge($lineId),
                InvoicingSlots::RECURRING_LINE_ACTIONS => [$this->action('margin.rebill.link.open', 'app_margin_rebill_link', $lineId)],
                InvoicingSlots::INVOICE_LINE_BADGES => $this->pairingBadge($lineId),
                InvoicingSlots::INVOICE_LINE_ACTIONS => 'advance' === ($context['kind'] ?? null) ? [] : [[] !== $this->pairings->ofLines([$lineId])
                    ? $this->action('margin.rebill.unpair.open', 'app_margin_rebill_unpair', $lineId)
                    : $this->action('margin.rebill.pair.open', 'app_margin_rebill_pair', $lineId)],
                default => [],
            };
        } catch (MarginRefused) {
            return [];
        }
    }

    /**
     * The cost the line of a recurring invoice rebills, and what keeps it from being rebilled, if anything.
     *
     * @return list<SlotItem>
     */
    private function linkBadge(string $lineId): array
    {
        $link = $this->links->ofLine($lineId);
        if (!$link instanceof RebillLinkView) {
            return [];
        }

        return [
            $this->badge($this->translator->trans('margin.rebill.badge.link', ['name' => $link->plannedItemName]), 'gray'),
            // What keeps the line from being rebilled is a problem with the line, said under its text.
            ...array_map(fn (string $warning): SlotItem => new SlotItem(data: ['alert' => $this->translator->trans('margin.rebill.warning.'.$warning)]), $link->warnings),
        ];
    }

    /**
     * @return list<SlotItem>
     */
    private function pairingBadge(string $lineId): array
    {
        $pairing = $this->pairings->ofLines([$lineId])[$lineId] ?? null;

        // @infection-ignore-all monthLabel() reads a day as its month, so the cut only makes the call plain.
        return null === $pairing ? [] : [$this->badge($this->translator->trans('margin.rebill.badge.pairing', ['name' => $pairing->plannedItemName, 'month' => $this->screen->monthLabel(substr($pairing->occurrenceOn, 0, 7))]), 'gray')];
    }

    private function badge(string $label, string $tone): SlotItem
    {
        return new SlotItem(data: ['label' => $label, 'tone' => $tone]);
    }

    /**
     * An entry of the line's row menu that opens its dialog over the invoice.
     */
    private function action(string $label, string $route, string $lineId): SlotItem
    {
        return new SlotItem(data: ['label' => $this->translator->trans($label), 'href' => $this->urls->generate($route, ['id' => $lineId]), 'dialog' => true]);
    }
}

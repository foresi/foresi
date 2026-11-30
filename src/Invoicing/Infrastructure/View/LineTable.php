<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\View;

use Foresi\Invoicing\Application\View\InvoiceLineLists;
use Foresi\Invoicing\Infrastructure\Column\LineRow;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Ui\Slot\SlotRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The lines on the detail of an issued document or of a recurring invoice as a list with views
 * (docs/design/list-pages.md, rule 10), with what other modules add to each line (InvoicingSlots):
 * badges after its text, a problem said under it and entries of its row menu.
 */
final readonly class LineTable
{
    /**
     * @param ListTables<WorkingState> $listTable
     */
    public function __construct(
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private SlotRegistry $slots,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * A line with what the slots add to it.
     *
     * @param array{id: string, text: string, quantity: string, price: string, rate: string, total: string} $line
     * @param array<string, mixed>                                                                          $context the slots' context, the line's id included
     */
    public function row(array $line, string $badgeSlot, ?string $actionSlot, array $context): LineRow
    {
        $badges = [];
        $alerts = [];
        foreach ($this->slots->items($badgeSlot, $context) as $item) {
            if (\is_string($item->data['alert'] ?? null)) {
                $alerts[] = $item->data['alert'];
            } elseif (\is_string($item->data['label'] ?? null) && \is_string($item->data['tone'] ?? null)) {
                $badges[] = ['label' => $item->data['label'], 'tone' => $item->data['tone']];
            }
        }
        $actions = null === $actionSlot ? [] : array_values(array_filter(array_map(static fn (SlotItem $item): ?array => \is_string($item->data['label'] ?? null) && \is_string($item->data['href'] ?? null)
            ? ['label' => $item->data['label'], 'href' => $item->data['href'], 'dialog' => true === ($item->data['dialog'] ?? false)]
            : null, $this->slots->items($actionSlot, $context))));

        return new LineRow($line['id'], $line['text'], $line['quantity'], $line['price'], $line['rate'], $line['total'], $badges, [] === $alerts ? null : implode(' ', $alerts), $actions);
    }

    /**
     * @param list<LineRow>         $lines      in the document's order
     * @param array<string, string> $parameters the route's own parameters, the document's id
     *
     * @return array<string, mixed> the table _list_table takes
     */
    public function of(ListSlot $slot, ListDefinition $list, string $route, array $parameters, array $lines): array
    {
        $row = static fn (LineRow $line, WorkingState $working): array => [
            'id' => $line->id,
            'label' => $line->text,
            // A phone shows the quantity, the price and the rate under the text, as Shopify's order detail does.
            'secondary' => $line->quantity.' × '.$line->price.('' === $line->rate ? '' : ' · '.$line->rate),
            'alert' => null === $line->alert ? null : ['text' => $line->alert, 'column' => 'text'],
            'cells' => $working->display->cells($line),
            'actions' => array_map(static fn (array $action): array => ['label' => $action['label'], 'href' => $action['href'], 'method' => 'GET', 'dialog' => $action['dialog']], $line->actions),
        ];
        $valueOf = static fn (LineRow $line, string $field): mixed => match ($field) {
            InvoiceLineLists::TEXT => $line->text,
            InvoiceLineLists::RATE => $line->rate,
            default => null,
        };
        $id = InvoiceLineLists::INVOICE === $list->key ? 'invoice-lines' : 'recurring-lines';
        $page = $this->listTable->of($slot, $list, $list->key, $route, $id, $lines, $row, $valueOf, static fn (LineRow $line): string => $line->text, $this->translator->trans('invoice.line.search'), parameters: $parameters);

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }
}

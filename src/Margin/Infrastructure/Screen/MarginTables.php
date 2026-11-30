<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Infrastructure\Screen;

use Foresi\Margin\Application\MarginTableView;
use Foresi\Margin\Application\View\MarginClientLists;
use Foresi\Margin\Infrastructure\Column\MarginClientColumns;
use Foresi\Margin\Infrastructure\Column\MarginLine;
use Foresi\Margin\Infrastructure\Controller\MarginPageController;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Application\View\RowConditions;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The table of the Margin page as a list with views: its records are the lines of the rows a filter
 * and the search keep, with their totals after them.
 */
final readonly class MarginTables
{
    public function __construct(
        private MarginClientLists $lists,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private MarginScreen $screen,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Where the builder's Apply (spec D11) leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function built(Request $request): ?array
    {
        return $this->listTable->built(ListSlot::first($request->query->all()), $this->lists->list());
    }

    /**
     * @return array<string, mixed>
     */
    public function clients(Request $request, MarginTableView $table): array
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        $lines = $this->screen->lines($table);
        $records = function (ViewFilter $filter, string $text) use ($list, $lines): array {
            $kept = RowConditions::filter($lines, $filter, $list, self::valueOf(...), new \DateTimeImmutable('today'));
            if ('' !== $text) {
                $kept = array_values(array_filter($kept, static fn (MarginLine $line): bool => false !== mb_stripos($line->label, $text)));
            }

            return $this->screen->withTotals($kept, \count($kept) === \count($lines));
        };
        $row = fn (MarginLine $line, WorkingState $working): array => $this->screen->row($line, $table->unassignedDocuments) + ['cells' => $working->display->cells($line)];
        $parameters = array_filter(['from' => trim($request->query->getString('from')), 'to' => trim($request->query->getString('to'))], static fn (string $month): bool => '' !== $month);
        $page = $this->listTable->of($slot, $list, MarginClientColumns::LIST, MarginPageController::ROUTE, 'margin', $records, $row, null, null, $this->translator->trans('margin.list.search'), context: static fn (): array => ['months' => $table->months], parameters: $parameters);

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    private static function valueOf(MarginLine $line, string $field): ?string
    {
        return match ($field) {
            MarginClientLists::CLIENT => 'client' === $line->kind ? $line->label : null,
            MarginClientLists::KIND => $line->kind,
            MarginClientLists::LINE => $line->line,
            default => null,
        };
    }
}

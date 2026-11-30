<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Vat\Infrastructure\Screen;

use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Vat\Application\PeriodView;
use Foresi\Vat\Application\View\VatPartLists;
use Foresi\Vat\Application\View\VatPeriodLists;
use Foresi\Vat\Infrastructure\Column\VatPartColumns;
use Foresi\Vat\Infrastructure\Column\VatPartRow;
use Foresi\Vat\Infrastructure\Column\VatPeriodColumns;
use Foresi\Vat\Infrastructure\Controller\VatController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tables of the VAT pages as lists with views: the periods of a year and the parts of one period.
 */
final readonly class VatTables
{
    public function __construct(
        private VatPeriodLists $periodLists,
        private VatPartLists $partLists,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private VatScreen $screen,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Where the builder's Apply (spec D11) of the periods leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function periodsBuilt(Request $request): ?array
    {
        return $this->listTable->built(ListSlot::first($request->query->all()), $this->periodLists->list());
    }

    /**
     * @param list<PeriodView> $periods oldest first
     *
     * @return array<string, mixed>
     */
    public function periods(Request $request, array $periods): array
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->periodLists->list();
        // A period opens in the side sheet (docs/design/overlays.md).
        $row = fn (PeriodView $view, WorkingState $working): array => ['id' => $view->period->key, 'href' => $this->screen->href($view), 'label' => $this->screen->periodLabel($view->period), 'cells' => $working->display->cells($view)];
        $valueOf = static fn (PeriodView $view, string $field): mixed => match ($field) {
            VatPeriodLists::STATE => $view->state->value,
            VatPeriodLists::DUE => $view->awaitedOn(),
            default => null,
        };
        $year = $request->query->getString('year');
        $page = $this->listTable->of($slot, $list, VatPeriodColumns::LIST, VatController::ROUTE, 'vat-periods', $periods, $row, $valueOf, fn (PeriodView $view): string => $this->screen->periodLabel($view->period), $this->translator->trans('vat.list.search_periods'), parameters: '' === $year ? [] : ['year' => $year]);

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * Where the builder's Apply of the parts of a period leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function partsBuilt(Request $request): ?array
    {
        return $this->listTable->built(ListSlot::first($request->query->all()), $this->partLists->list());
    }

    /**
     * @param string           $key   the period's
     * @param list<VatPartRow> $parts
     *
     * @return array<string, mixed>
     */
    public function parts(Request $request, string $key, array $parts): array
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->partLists->list();
        $row = static fn (VatPartRow $row, WorkingState $working): array => ['id' => $row->key, 'cells' => $working->display->cells($row)];
        $page = $this->listTable->of($slot, $list, VatPartColumns::LIST, VatController::ROUTE.'_period', 'vat-parts', $parts, $row, static fn (VatPartRow $row, string $field): ?string => VatPartLists::PART === $field ? $row->key : null, static fn (VatPartRow $row): string => $row->label, $this->translator->trans('vat.list.search_parts'), parameters: ['key' => $key]);

        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }
}

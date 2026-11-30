<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Infrastructure\Controller;

use Foresi\Idoklad\Application\View\IdokladHistoryLists;
use Foresi\Idoklad\Application\View\IdokladPullLists;
use Foresi\Idoklad\Application\View\IdokladStageLists;
use Foresi\Idoklad\Application\View\IdokladYearLists;
use Foresi\Idoklad\Infrastructure\Column\IdokladHistoryColumns;
use Foresi\Idoklad\Infrastructure\Column\IdokladHistoryRow;
use Foresi\Idoklad\Infrastructure\Column\IdokladPullColumns;
use Foresi\Idoklad\Infrastructure\Column\IdokladPullRow;
use Foresi\Idoklad\Infrastructure\Column\IdokladStageColumns;
use Foresi\Idoklad\Infrastructure\Column\IdokladStageRow;
use Foresi\Idoklad\Infrastructure\Column\IdokladYearColumns;
use Foresi\Idoklad\Infrastructure\Column\IdokladYearRow;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTablePage;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tables of the move from iDoklad as lists with views (docs/design/list-pages.md, rules 8 to
 * 10): the history, the latest pull, and the sections and the years of a report, which share the
 * page of a check or a run, the years under their own slot.
 */
final readonly class IdokladTables
{
    private const string YEARS = 'years';

    public function __construct(
        private IdokladHistoryLists $historyLists,
        private IdokladPullLists $pullLists,
        private IdokladStageLists $stageLists,
        private IdokladYearLists $yearLists,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Where the builder's Apply (spec D11) of the history leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function historyBuilt(Request $request): ?array
    {
        return $this->listTable->built(ListSlot::first($request->query->all()), $this->historyLists->list());
    }

    /**
     * @param list<IdokladHistoryRow> $records the latest first
     *
     * @return array<string, mixed>
     */
    public function history(Request $request, string $firmId, array $records): array
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->historyLists->list();
        $row = static fn (IdokladHistoryRow $row, WorkingState $working): array => ['id' => $row->id, 'label' => $row->what, 'cells' => $working->display->cells($row)]
            // A run is a small record: it opens in a modal over the history (docs/design/overlays.md).
            + (null === $row->href ? [] : ['href' => $row->href, 'opens' => 'dialog']);
        $valueOf = static fn (IdokladHistoryRow $row, string $field): mixed => match ($field) {
            IdokladHistoryLists::WHEN => $row->at,
            IdokladHistoryLists::WHAT => $row->kind,
            IdokladHistoryLists::RECORDS => $row->records,
            IdokladHistoryLists::STATE => $row->state,
            default => null,
        };

        return $this->with($slot, $list, $this->listTable->of($slot, $list, IdokladHistoryColumns::LIST, 'app_idoklad_history', 'idoklad-history', $records, $row, $valueOf, static fn (IdokladHistoryRow $row): string => $row->what.' '.$row->badge['label'], $this->translator->trans('idoklad.list.search_history'), parameters: ['id' => $firmId]));
    }

    /**
     * Where the builder's Apply of the latest pull leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function pullBuilt(Request $request): ?array
    {
        return $this->listTable->built(ListSlot::first($request->query->all()), $this->pullLists->list());
    }

    /**
     * @param list<IdokladPullRow> $records
     *
     * @return array<string, mixed>
     */
    public function pull(Request $request, string $firmId, array $records): array
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->pullLists->list();
        $row = static fn (IdokladPullRow $row, WorkingState $working): array => ['id' => $row->resource, 'cells' => $working->display->cells($row)];
        $valueOf = static fn (IdokladPullRow $row, string $field): string|int => IdokladPullLists::LIST === $field ? $row->label : $row->records;

        return $this->with($slot, $list, $this->listTable->of($slot, $list, IdokladPullColumns::LIST, 'app_idoklad_pull', 'idoklad-pull', $records, $row, $valueOf, static fn (IdokladPullRow $row): string => $row->label, $this->translator->trans('idoklad.list.search_pull'), parameters: ['id' => $firmId]));
    }

    /**
     * Where the builder's Apply of either table of a report leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function reportBuilt(Request $request): ?array
    {
        [$stages, $years] = $this->slots($request);

        return $this->listTable->built($stages, $this->stageLists->list()) ?? $this->listTable->built($years, $this->yearLists->list());
    }

    /**
     * The sections and the years of a report on the page of its check or run.
     *
     * @param array<string, string> $parameters the page's own
     * @param list<IdokladStageRow> $stages
     * @param list<IdokladYearRow>  $years      the latest first
     *
     * @return array{stages: array<string, mixed>, years: array<string, mixed>}
     */
    public function report(Request $request, string $route, array $parameters, array $stages, array $years): array
    {
        [$stageSlot, $yearSlot] = $this->slots($request);
        $stageList = $this->stageLists->list();
        $yearList = $this->yearLists->list();
        $stage = static fn (IdokladStageRow $row, WorkingState $working): array => ['id' => $row->stage, 'cells' => $working->display->cells($row)];
        $stageValue = static fn (IdokladStageRow $row, string $field): string|int => IdokladStageLists::STAGE === $field ? $row->label : $row->count($field);
        $year = static fn (IdokladYearRow $row, WorkingState $working): array => ['id' => 'y'.$row->year, 'cells' => $working->display->cells($row)];
        $yearValue = static fn (IdokladYearRow $row, string $field): mixed => match ($field) {
            IdokladYearLists::YEAR => $row->year,
            IdokladYearLists::DIFFERS => $row->differs(),
            IdokladYearLists::UNEXPLAINED => $row->unexplained,
            IdokladYearLists::FOREIGN => $row->foreign,
            default => null,
        };

        return [
            'stages' => $this->with($stageSlot, $stageList, $this->listTable->of($stageSlot, $stageList, IdokladStageColumns::LIST, $route, 'idoklad-stages', $stages, $stage, $stageValue, static fn (IdokladStageRow $row): string => $row->label, $this->translator->trans('idoklad.list.search_stages'), parameters: $parameters)),
            'years' => $this->with($yearSlot, $yearList, $this->listTable->of($yearSlot, $yearList, IdokladYearColumns::LIST, $route, 'idoklad-years', $years, $year, $yearValue, static fn (IdokladYearRow $row): string => $row->year, $this->translator->trans('idoklad.list.search_years'), parameters: $parameters)),
        ];
    }

    /**
     * @return array{ListSlot, ListSlot} of the sections and of the years
     */
    private function slots(Request $request): array
    {
        $page = $request->query->all();

        return [ListSlot::first($page, self::YEARS), ListSlot::named(self::YEARS, $page)];
    }

    /**
     * @return array<string, mixed>
     */
    private function with(ListSlot $slot, ListDefinition $list, ListTablePage $page): array
    {
        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }
}

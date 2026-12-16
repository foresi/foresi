<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Integration\Ui\Screen;

use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\View\ForecastLists;
use Foresi\CashFlow\Infrastructure\Column\ForecastRow;
use Foresi\CashFlow\Infrastructure\Screen\ForecastScreen;
use Foresi\CashFlow\Integration\Ui\Column\ForecastColumns;
use Foresi\CashFlow\Integration\Ui\Controller\CashFlowController;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The table of the Cash flow page as a list with views. The filter and the search decide what is
 * forecast, so the forecast is built for them, once, and the rest of the page is told of the same one.
 */
final readonly class ForecastTable
{
    private const int MAX_SEARCH = 100;

    public function __construct(
        private ForecastLists $lists,
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private ForecastScreen $screen,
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
     * The forecast of the page's view, filter and search, and its table.
     *
     * @return array{Forecast, array<string, mixed>}
     *
     * @throws \Foresi\CashFlow\Application\CashFlowRefused
     */
    public function of(Request $request): array
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        $text = $this->text($request);
        $forecast = null;
        $keep = [];
        // The columns' context comes before the records, and both are of one forecast.
        $context = function (ViewFilter $shown) use (&$forecast, &$keep, $text): array {
            $forecast = $this->screen->forecast(ForecastLists::periods($shown), ForecastLists::certainties($shown), $text, ForecastLists::scenarios($shown));
            // The links to a cell's items keep what decides its flows: the certainties and the scenario shown.
            $certainties = new ViewFilter([...$shown->on(ForecastLists::CERTAINTY), ...$shown->on(ForecastLists::SCENARIO)]);
            $keep = ([] === $certainties->conditions ? [] : [WorkingFilter::PARAM => WorkingFilter::encode($certainties)]) + ('' === $text ? [] : ['q' => $text]);

            return ['forecast' => $forecast];
        };
        $records = function () use (&$forecast, &$keep): array {
            return $forecast instanceof Forecast ? $this->screen->rows($forecast, $keep) : [];
        };
        $row = static fn (ForecastRow $row, WorkingState $working): array => ['id' => $row->key, 'kind' => $row->kind, 'cells' => $working->display->cells($row)];
        $page = $this->listTable->of($slot, $list, ForecastColumns::LIST, CashFlowController::ROUTE, 'cash-flow', $records, $row, null, null, $this->translator->trans('cash_flow.search_label'), context: $context);
        \assert($forecast instanceof Forecast);

        return [$forecast, $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot))];
    }

    /**
     * The filter an address's "f" carries, such as that of a link to the items, or none when it has none the list reads.
     */
    public function filter(Request $request): ViewFilter
    {
        return WorkingFilter::decode($request->query->getString(WorkingFilter::PARAM), $this->lists->list()) ?? new ViewFilter();
    }

    /**
     * The text searched for.
     */
    public function text(Request $request): string
    {
        return trim(mb_substr($request->query->getString('q'), 0, self::MAX_SEARCH));
    }
}

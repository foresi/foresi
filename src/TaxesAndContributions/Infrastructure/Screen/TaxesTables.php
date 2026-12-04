<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Screen;

use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTablePage;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Application\View\RowConditions;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\TaxesAndContributions\Application\View\MethodComparisonLists;
use Foresi\TaxesAndContributions\Application\View\TaxForecastLists;
use Foresi\TaxesAndContributions\Application\View\TaxPaymentLists;
use Foresi\TaxesAndContributions\Application\View\TaxSummaryLists;
use Foresi\TaxesAndContributions\Infrastructure\Column\ComparisonRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\MethodComparisonColumns;
use Foresi\TaxesAndContributions\Infrastructure\Column\PaymentRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\SummaryRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxForecastColumns;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxForecastRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxPaymentColumns;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxSummaryColumns;
use Foresi\TaxesAndContributions\Infrastructure\Controller\TaxesController;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tables of the Taxes and contributions page as lists with views, each in its own list slot
 * (docs/design/list-pages.md, rules 9 and 11): what the owner keeps first, with today's bare
 * parameters, then the forecast by source, the payments and the expense methods compared. The year is
 * the context of their rows, a parameter every link of theirs keeps.
 */
final readonly class TaxesTables
{
    public const string FORECAST = 'forecast';
    public const string PAYMENTS = 'payments';
    public const string COMPARISON = 'comparison';

    public function __construct(
        private TaxSummaryLists $summaryLists,
        private TaxForecastLists $forecastLists,
        private TaxPaymentLists $paymentLists,
        private MethodComparisonLists $comparisonLists,
        /** @var ListTables<WorkingState> */
        private ListTables $listTable,
        private FilterSheet $filterSheet,
        private TaxesScreen $screen,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Where the builder's Apply (spec D11) of any of the tables leads; null for no Apply.
     *
     * @return array<array-key, mixed>|null
     */
    public function built(Request $request): ?array
    {
        [$summary, $forecast, $payments, $comparison] = $this->slots($request);

        return $this->listTable->built($summary, $this->summaryLists->list())
            ?? $this->listTable->built($forecast, $this->forecastLists->list())
            ?? $this->listTable->built($payments, $this->paymentLists->list())
            ?? $this->listTable->built($comparison, $this->comparisonLists->list());
    }

    /**
     * What the owner keeps, its levies and take-home adding up the figures a filter keeps.
     *
     * @param array{rows: list<SummaryRow>, toDate: bool, yearEnd: bool} $summary
     *
     * @return array<string, mixed>
     */
    public function summary(Request $request, array $summary, bool $forecast): array
    {
        $slot = $this->slots($request)[0];
        $list = $this->summaryLists->list();
        $rows = $summary['rows'];
        $figures = array_values(array_filter($rows, static fn (SummaryRow $row): bool => \in_array($row->key, TaxSummaryLists::ROWS, true)));
        $records = function (ViewFilter $filter, string $text) use ($list, $rows, $figures): array {
            $kept = RowConditions::filter($figures, $filter, $list, static fn (SummaryRow $row, string $field): ?string => TaxSummaryLists::ROW === $field ? $row->key : null, new \DateTimeImmutable('today'));
            if ('' !== $text) {
                $kept = array_values(array_filter($kept, static fn (SummaryRow $row): bool => false !== mb_stripos($row->label, $text)));
            }

            return $this->screen->withTotals($kept, $rows);
        };
        $row = static fn (SummaryRow $row, WorkingState $working): array => ['id' => $row->key, 'cells' => $working->display->cells($row)] + (null === $row->kind ? [] : ['kind' => $row->kind]);
        $context = ['toDate' => $summary['toDate'], 'yearEnd' => $summary['yearEnd'], 'forecast' => $forecast];

        return $this->with($slot, $list, $this->listTable->of($slot, $list, TaxSummaryColumns::LIST, TaxesController::ROUTE, 'taxes-summary', $records, $row, null, null, $this->translator->trans('taxes.list.search_rows'), context: static fn (): array => $context, parameters: $this->year($request)));
    }

    /**
     * @param list<TaxForecastRow> $rows
     *
     * @return array<string, mixed>
     */
    public function forecast(Request $request, array $rows): array
    {
        $slot = $this->slots($request)[1];
        $list = $this->forecastLists->list();
        $row = static fn (TaxForecastRow $row, WorkingState $working): array => ['id' => $row->key, 'cells' => $working->display->cells($row)];

        return $this->with($slot, $list, $this->listTable->of($slot, $list, TaxForecastColumns::LIST, TaxesController::ROUTE, 'taxes-forecast', $rows, $row, static fn (TaxForecastRow $row, string $field): ?string => TaxForecastLists::CERTAINTY === $field ? $row->key : null, static fn (TaxForecastRow $row): string => $row->label, $this->translator->trans('taxes.list.search_sources'), parameters: $this->year($request)));
    }

    /**
     * @param list<PaymentRow> $rows by due day
     *
     * @return array<string, mixed>
     */
    public function payments(Request $request, array $rows): array
    {
        $slot = $this->slots($request)[2];
        $list = $this->paymentLists->list();
        $row = static fn (PaymentRow $row, WorkingState $working): array => ['id' => $row->key, 'cells' => $working->display->cells($row)];
        $valueOf = static fn (PaymentRow $row, string $field): mixed => match ($field) {
            TaxPaymentLists::STATE => $row->state,
            TaxPaymentLists::DUE => $row->dueOn,
            default => null,
        };

        return $this->with($slot, $list, $this->listTable->of($slot, $list, TaxPaymentColumns::LIST, TaxesController::ROUTE, 'taxes-payments', $rows, $row, $valueOf, static fn (PaymentRow $row): string => $row->label, $this->translator->trans('taxes.list.search_payments'), parameters: $this->year($request)));
    }

    /**
     * @param array{methods: array<string, bool>, rows: list<ComparisonRow>} $comparison
     *
     * @return array<string, mixed>
     */
    public function comparison(Request $request, array $comparison): array
    {
        $slot = $this->slots($request)[3];
        $list = $this->comparisonLists->list();
        $row = static fn (ComparisonRow $row, WorkingState $working): array => ['id' => $row->key, 'cells' => $working->display->cells($row)] + (null === $row->kind ? [] : ['kind' => $row->kind]);
        $methods = $comparison['methods'];

        return $this->with($slot, $list, $this->listTable->of($slot, $list, MethodComparisonColumns::LIST, TaxesController::ROUTE, 'taxes-comparison', $comparison['rows'], $row, static fn (ComparisonRow $row, string $field): ?string => MethodComparisonLists::ROW === $field ? $row->key : null, static fn (ComparisonRow $row): string => $row->label, $this->translator->trans('taxes.list.search_rows'), context: static fn (): array => ['methods' => $methods], parameters: $this->year($request)));
    }

    /**
     * @return array{ListSlot, ListSlot, ListSlot, ListSlot} of the summary, the forecast, the payments and the comparison
     */
    private function slots(Request $request): array
    {
        $page = $request->query->all();

        return [
            ListSlot::first($page, self::FORECAST, self::PAYMENTS, self::COMPARISON),
            ListSlot::named(self::FORECAST, $page),
            ListSlot::named(self::PAYMENTS, $page),
            ListSlot::named(self::COMPARISON, $page),
        ];
    }

    /**
     * @return array<string, string> the year the page shows, when the address names it
     */
    private function year(Request $request): array
    {
        $year = trim($request->query->getString('year'));

        return '' === $year ? [] : ['year' => $year];
    }

    /**
     * @return array<string, mixed>
     */
    private function with(ListSlot $slot, ListDefinition $list, ListTablePage $page): array
    {
        return $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }
}

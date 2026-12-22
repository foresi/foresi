<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Screen;

use Foresi\CashFlow\Application\AccountOpening;
use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\ForecastLine;
use Foresi\CashFlow\Application\Forecasts;
use Foresi\CashFlow\Application\HiddenTotal;
use Foresi\CashFlow\Application\PeriodForecast;
use Foresi\CashFlow\Application\ScenarioSeries;
use Foresi\CashFlow\Application\UndatedForecast;
use Foresi\CashFlow\Application\UndatedLine;
use Foresi\CashFlow\Application\View\ForecastLists;
use Foresi\CashFlow\Contract\FlowCategory;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Contract\FlowDirection;
use Foresi\CashFlow\Contract\FlowFlag;
use Foresi\CashFlow\Contract\PeriodKind;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\CashFlow\Infrastructure\Column\ForecastFigure;
use Foresi\CashFlow\Infrastructure\Column\ForecastRow;
use Foresi\CashFlow\Infrastructure\ScenarioNames;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Application\Format\MoneyText;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the Cash flow page shows of a forecast: the four figures, what is
 * missing from it, and the table of its periods, as Agicap lays out the
 * categories as rows and the periods as columns. The page asks
 * Forecasts::of() directly (docs/cash-flow.md), so the screen and the API
 * read one forecast.
 */
final readonly class ForecastScreen
{
    /** The view of twelve calendar months: no week in front of them. */
    public const string MONTHS = ForecastLists::MONTHS;
    /** The view of thirteen weeks, about three months, as Float's weekly view and Agicap's display frequency. */
    public const string WEEKS = ForecastLists::WEEKS;
    public const int MONTH_COUNT = 12;
    public const int WEEK_COUNT = 13;
    /** The key of the "No date" column, after the last period: what is expected without a day, outside the balance. */
    public const string UNDATED = 'undated';

    /**
     * Where the record of an item opens in place, in the same sheet
     * (docs/design/overlays.md), by the subject type its source gives; a
     * planned item by its direction. A module that is not installed has no
     * route, so its items stay plain text.
     */
    public const array RECORDS = [
        'invoice' => 'app_invoice_show',
        'recurring_invoice' => 'app_recurring_show',
        'received_document' => 'app_received_document',
        'planned_item:in' => 'app_cash_flow_planned_income_item',
        'planned_item:out' => 'app_cash_flow_planned_costs_item',
    ];

    /**
     * Where the day of an item that is no document is set, by its subject
     * type: the dialog of its own module, over the sheet. A won deal's planned
     * invoice is dated on the deal's billing plan.
     */
    public const array DAYS = [
        'deal_billing_entry' => 'app_deal_billing_entry_day',
    ];

    /** Where an item that is no record is read: a page of its own, which closes the sheet. */
    private const array PAGES = [
        'tax_payment' => 'app_taxes',
    ];

    /** Where an item is read on the page of the record it belongs to, by its own id, which closes the sheet: a planned invoice on its deal, a project's unbilled time in the time report, a project's remaining budget on its Budget tab. */
    private const array OWNER_PAGES = [
        'deal_billing_entry' => 'app_deal_billing_entry',
        // The unbilled time of a project, in the time report, where it is invoiced.
        'project_unbilled_time' => 'app_time_unbilled',
        // The remaining budget of a project, on its Budget tab, where the budget is kept (ADR 0067).
        'project_remaining_budget' => 'app_time_budget',
    ];

    public function __construct(
        private Forecasts $forecasts,
        private InstanceClock $clock,
        private MoneyText $money,
        private LocaleSwitcher $locales,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private CashFlowStore $store,
        private ScenarioNames $scenarioNames,
    ) {
    }

    /**
     * The forecast of one granularity: twelve calendar months, or thirteen weeks
     * from this one. Weeks are used while a week starts on or before
     * weeks_until, so a day before today leaves none and the months start
     * today; for the weeks the months past the thirteenth week are dropped, and
     * the lowest point and the first day below the minimum are those of the
     * weeks kept.
     *
     * @param list<FlowCertainty>|null $certainties the flows counted; all when null
     * @param string                   $text        the flows counted hold it in their labels; all when empty
     * @param list<string>|null        $scenarios   the scenarios shown (ADR 0055): the main one among them as the forecast, else the first, and
     *                                              the others as comparisons; every scenario when null
     *
     * @throws \Foresi\CashFlow\Application\CashFlowRefused
     */
    public function forecast(string $view = self::MONTHS, ?array $certainties = null, string $text = '', ?array $scenarios = null): Forecast
    {
        $today = $this->clock->today();
        [$scenario, $compare] = $this->shown($scenarios);
        if (self::WEEKS !== $view) {
            return $this->forecasts->of(null, self::MONTH_COUNT, $today->modify('-1 day')->format('Y-m-d'), $certainties, $text, $scenario, $compare);
        }
        $lastWeek = $today->modify('monday this week')->modify(\sprintf('+%d weeks', self::WEEK_COUNT - 1));
        $lastDay = $lastWeek->modify('+6 days');
        $months = ((int) $lastDay->format('Y') - (int) $today->format('Y')) * 12 + (int) $lastDay->format('n') - (int) $today->format('n') + 1;

        return $this->weeksOnly($this->forecasts->of(null, $months, $lastWeek->format('Y-m-d'), $certainties, $text, $scenario, $compare));
    }

    /**
     * The scenario a page shows as the forecast and the others it draws next to it: of the scenarios kept, in their
     * order, the main one when it is kept, else the first; every scenario when null, and the main one alone when the
     * filter keeps none. Nothing before the instance has a scenario.
     *
     * @param list<string>|null $kept
     *
     * @return array{?string, list<string>}
     */
    private function shown(?array $kept): array
    {
        $all = $this->store->scenarios();
        if ([] === $all) {
            return [null, []];
        }
        $shown = null === $kept ? $all : array_values(array_filter($all, static fn (Scenario $scenario): bool => \in_array($scenario->id(), $kept, true)));
        $main = array_find($all, static fn (Scenario $scenario): bool => $scenario->isMain()) ?? $all[0];
        if ([] === $shown) {
            return [$main->id(), []];
        }
        $first = \in_array($main, $shown, true) ? $main : $shown[0];

        return [$first->id(), array_values(array_map(static fn (Scenario $scenario): string => $scenario->id(), array_filter($shown, static fn (Scenario $scenario): bool => $scenario !== $first)))];
    }

    /**
     * The name of a scenario by its id, the main plan in the person's language for one never renamed.
     */
    public function scenarioName(?string $id): ?string
    {
        $scenario = null === $id ? null : $this->store->scenario($id);

        return $scenario instanceof Scenario ? $this->scenarioNames->of($scenario) : null;
    }

    /**
     * The view a period key belongs to: "2026-W48" is a week, "2026-12" a month.
     */
    public static function viewOf(string $key): string
    {
        return str_contains($key, '-W') ? self::WEEKS : self::MONTHS;
    }

    /**
     * What Ui:BalanceChart draws: money in and out and the closing of each
     * period in whole units, with the texts of its tooltip.
     *
     * @return array{periods: list<array<string, mixed>>, others: list<array{label: string, closings: list<int>, closingTexts: list<string>, note: string}>, minimum: ?int, minimumText: ?string, label: string, legend: array<string, string>}
     */
    public function chart(Forecast $forecast): array
    {
        $periods = [];
        foreach ($forecast->periods as $index => $period) {
            $in = $this->total($period->inflows, $period->opening);
            $out = $this->total($period->outflows, $period->opening);
            $periods[] = [
                'label' => $this->shortLabel($period, 0 === $index),
                'in' => $this->units($in),
                'out' => $this->units($out),
                'closing' => $this->units($period->closing),
                'inText' => $this->whole($in),
                'outText' => $this->whole($out),
                'closingText' => $this->whole($period->closing),
                'below' => $forecast->minimum instanceof Money && $period->closing->minor() < $forecast->minimum->minor(),
            ];
        }
        $weeks = [] !== $forecast->periods && PeriodKind::Week === $forecast->periods[0]->period->kind;
        $others = [];
        foreach ($forecast->comparisons as $series) {
            $others[] = [
                'label' => $this->scenarioName($series->scenarioId) ?? '',
                'closings' => array_map($this->units(...), $series->closings),
                'closingTexts' => array_map($this->whole(...), $series->closings),
                'note' => $this->trans('cash_flow.chart.other_note', ['end' => $this->whole($series->end), 'lowest' => $this->whole($series->lowest)]),
            ];
        }
        $main = [] === $others ? null : $this->scenarioName($forecast->scenarioId);

        return [
            'periods' => $periods,
            'others' => $others,
            'minimum' => $forecast->minimum instanceof Money ? $this->units($forecast->minimum) : null,
            'minimumText' => $forecast->minimum instanceof Money ? $this->whole($forecast->minimum) : null,
            'label' => $this->trans($weeks ? 'cash_flow.chart.label_weeks' : 'cash_flow.chart.label_months'),
            'legend' => [
                'in' => $this->trans('cash_flow.table.in'),
                'out' => $this->trans('cash_flow.table.out'),
                'closing' => null === $main ? $this->trans('cash_flow.table.closing') : $this->trans('cash_flow.chart.closing_of', ['scenario' => $main]),
                'minimum' => $this->trans('cash_flow.kpi.minimum'),
            ],
        ];
    }

    /**
     * Whether there is anything to show: a balance or one expected amount.
     */
    public function isEmpty(Forecast $forecast): bool
    {
        if (array_any($forecast->accounts, static fn (AccountOpening $account): bool => $account->amount instanceof Money)) {
            return false;
        }

        return !$this->hasFlows($forecast);
    }

    /**
     * Whether any period, or the "No date" column, expects money in or out, what the caller may read or not.
     */
    public function hasFlows(Forecast $forecast): bool
    {
        return !$forecast->undated->isEmpty() || array_any($forecast->periods, static fn (PeriodForecast $period): bool => [] !== $period->lines || [] !== $period->hidden);
    }

    /**
     * @return list<array<string, mixed>> the tiles of Ui:KpiStrip
     */
    public function kpis(Forecast $forecast): array
    {
        $last = $forecast->periods[array_key_last($forecast->periods)] ?? null;
        $minimum = $forecast->minimum instanceof Money
            ? ['label' => $this->trans('cash_flow.kpi.minimum'), 'value' => $this->whole($forecast->minimum), 'badge' => $forecast->shortfallOn instanceof \DateTimeImmutable
                ? ['label' => $this->trans('cash_flow.kpi.below_on', ['day' => $this->day($forecast->shortfallOn)]), 'tone' => 'red']
                : ['label' => $this->trans('cash_flow.kpi.never_below'), 'tone' => 'green']]
            : ['label' => $this->trans('cash_flow.kpi.minimum'), 'value' => $this->trans('cash_flow.kpi.minimum_unset'), 'note' => $this->trans('cash_flow.kpi.minimum_unset_note')];

        // Money in without a day, such as won deals nobody has dated or unbilled time: shown, never in a
        // balance. A KPI strip holds four tiles (Ui:KpiStrip), so it rides on the last one, as its note and link.
        $undated = $forecast->undated;
        $in = $this->total($undated->inflows, $forecast->opening);
        $endDay = $last instanceof PeriodForecast ? $this->day($last->period->end) : null;
        $end = ['label' => $this->trans('cash_flow.kpi.end'), 'value' => $this->whole($last instanceof PeriodForecast ? $last->closing : $forecast->opening), 'note' => null !== $endDay ? $this->trans('cash_flow.kpi.on_day', ['day' => $endDay]) : null];
        if (!$in->isZero()) {
            $count = \count(array_filter($undated->lines, static fn (UndatedLine $line): bool => FlowDirection::In === $line->flow->direction))
                + array_sum(array_map(static fn (HiddenTotal $hidden): int => FlowDirection::In === $hidden->direction ? $hidden->count : 0, $undated->hidden));
            $readable = array_any($undated->lines, static fn (UndatedLine $line): bool => FlowDirection::In === $line->flow->direction);
            $note = $this->trans('cash_flow.kpi.undated_note', ['amount' => $this->whole($in), 'count' => $count]);
            $end['note'] = null !== $end['note'] ? $end['note'].' · '.$note : $note;
            $end['href'] = $readable ? $this->urls->generate('app_cash_flow_items', ['period' => self::UNDATED, 'direction' => FlowDirection::In->value]) : null;
        }

        return [
            ['label' => $this->trans('cash_flow.kpi.today'), 'value' => $this->whole($forecast->opening), 'note' => $this->origin($forecast)],
            ['label' => $this->trans('cash_flow.kpi.lowest'), 'value' => $this->whole($forecast->lowest), 'note' => $this->trans('cash_flow.kpi.on_day', ['day' => $this->day($forecast->lowestOn)])],
            $minimum,
            $end,
        ];
    }

    /**
     * What makes the forecast stale or incomplete, one sentence each, with the
     * account an Enter balance button should open with; null when nothing is missing.
     *
     * @return array{title: string, lines: list<string>, account: ?string}|null
     */
    public function alert(Forecast $forecast): ?array
    {
        if (!$forecast->stale && !$forecast->isIncomplete()) {
            return null;
        }
        $lines = [];
        $account = null;
        foreach ($forecast->accounts as $opening) {
            if (!$opening->amount instanceof Money) {
                $lines[] = $this->trans('cash_flow.alert.no_balance', ['account' => $this->accountName($opening->account)]);
                $account ??= $opening->account->id();
            }
        }
        if ([] === $forecast->accounts) {
            $lines[] = $this->trans('cash_flow.alert.no_account');
        } elseif ($forecast->stale && $forecast->balanceAsOf instanceof \DateTimeImmutable) {
            $lines[] = $this->trans('cash_flow.alert.stale', ['day' => $this->day($forecast->balanceAsOf)]);
        }
        foreach ($forecast->unavailableSources as $source) {
            $lines[] = $this->trans('cash_flow.alert.source', ['source' => $this->sourceName($source)]);
        }
        foreach ($forecast->unavailableRates as $currency) {
            $lines[] = $this->trans('cash_flow.alert.rate', ['currency' => $currency]);
        }

        return [
            'title' => $this->trans($forecast->isIncomplete() ? 'cash_flow.alert.incomplete_title' : 'cash_flow.alert.stale_title'),
            'lines' => $lines,
            'account' => $account,
        ];
    }

    /**
     * What a period column of the table is called and the second line of its header.
     *
     * @return array{string, string}
     */
    public function column(PeriodForecast $period): array
    {
        return [$this->columnLabel($period), $this->columnDetail($period)];
    }

    /**
     * What the "No date" column after the last period is called: what it holds is in no balance.
     *
     * @return array{string, string}
     */
    public function undatedColumn(): array
    {
        return [$this->trans('cash_flow.table.undated'), $this->trans('cash_flow.table.undated_detail')];
    }

    /**
     * The rows of the table, opening, money in and out by category and the closing, with a figure for
     * each period and, when something has no day, one of the "No date" column, which has no balance.
     * A figure of money in or out links to its items, which open in the sheet.
     *
     * @param array<string, string> $keep what the links to the items keep of the address: the filter
     *
     * @return list<ForecastRow>
     */
    public function rows(Forecast $forecast, array $keep = []): array
    {
        $undated = $forecast->undated->isEmpty() ? null : $forecast->undated;
        $flows = fn (string $key, string $label, FlowDirection $direction, ?FlowCategory $category): ForecastRow => new ForecastRow(
            $key,
            $category instanceof FlowCategory ? 'detail' : 'total',
            $this->trans($label),
            array_map(fn (PeriodForecast $period): ForecastFigure => $this->flowFigure($period, $direction, $category, $keep), $forecast->periods),
            $undated instanceof UndatedForecast ? $this->undatedFigure($undated, $direction, $category, $keep) : null,
        );
        // A balance has no figure in the "No date" column.
        $none = $undated instanceof UndatedForecast ? new ForecastFigure() : null;
        $rows = [new ForecastRow(ForecastRow::OPENING, 'total', $this->trans('cash_flow.table.opening'), array_map(fn (PeriodForecast $period): ForecastFigure => new ForecastFigure($period->opening, $this->whole($period->opening)), $forecast->periods), $none)];
        foreach ([FlowDirection::In, FlowDirection::Out] as $direction) {
            $rows[] = $flows($direction->value, 'cash_flow.table.'.$direction->value, $direction, null);
            foreach (FlowCategory::cases() as $category) {
                if (array_any($forecast->periods, static fn (PeriodForecast $period): bool => isset(self::flows($period, $direction)[$category->value]))
                    || isset((FlowDirection::In === $direction ? $forecast->undated->inflows : $forecast->undated->outflows)[$category->value])) {
                    $rows[] = $flows($direction->value.'.'.$category->value, 'cash_flow.category.'.$category->value, $direction, $category);
                }
            }
        }
        $rows[] = new ForecastRow(ForecastRow::CLOSING, 'closing', $this->trans('cash_flow.table.closing'), array_map(fn (PeriodForecast $period): ForecastFigure => new ForecastFigure($period->closing, $this->whole($period->closing), below: $forecast->minimum instanceof Money && $period->closing->minor() < $forecast->minimum->minor()), $forecast->periods), $none);

        return $rows;
    }

    /**
     * A figure as Ui:DataTable shows it; a closing below the minimum balance warns in red and in words.
     *
     * @return array<string, mixed>
     */
    public function figure(?ForecastFigure $figure): array
    {
        return array_filter([
            'figure' => $figure->text ?? '',
            'href' => $figure?->href,
            'none' => $this->trans('cash_flow.table.none'),
            'alert' => true === $figure?->below ? $this->trans('cash_flow.table.below_minimum') : null,
        ], static fn (?string $value): bool => null !== $value);
    }

    /**
     * The period of a key the table gave, or null when the forecast has none.
     */
    public function period(Forecast $forecast, string $key): ?PeriodForecast
    {
        return array_find($forecast->periods, static fn (PeriodForecast $period): bool => $period->period->key() === $key);
    }

    /**
     * The items of one cell: what a period expects in one direction, of one category or all.
     *
     * @return array{title: string, total: string, items: list<array{subject: string, label: string, href: ?string, inPlace: bool, certainty: string, certaintyTone: string, source: ?string, day: string, due: ?string, flags: list<array{label: string, tone: string}>, amount: string, czk: ?string, expected: ?array{label: string, href: string}}>}
     */
    public function items(PeriodForecast $period, FlowDirection $direction, ?FlowCategory $category): array
    {
        $items = [];
        $total = Money::ofMinor(0, $period->opening->currency());
        foreach ($period->lines as $line) {
            if ($line->flow->direction !== $direction || ($category instanceof FlowCategory && $line->flow->category !== $category)) {
                continue;
            }
            $total = $total->plus($line->amount);
            $items[] = $this->item($line, self::viewOf($period->period->key()));
        }
        $what = $this->trans(FlowDirection::In === $direction ? 'cash_flow.table.in' : 'cash_flow.table.out');
        if ($category instanceof FlowCategory) {
            $what .= ' · '.$this->trans('cash_flow.category.'.$category->value);
        }

        return [
            'title' => $what.' · '.$this->periodLabel($period),
            'total' => $this->money->shown($total),
            'items' => $items,
        ];
    }

    /**
     * The items of one cell of the "No date" column, each marked as having no day.
     *
     * @return array{title: string, total: string, items: list<array<string, mixed>>}
     */
    public function undatedItems(Forecast $forecast, FlowDirection $direction, ?FlowCategory $category): array
    {
        $items = [];
        $total = Money::ofMinor(0, $forecast->opening->currency());
        foreach ($forecast->undated->lines as $line) {
            if ($line->flow->direction !== $direction || ($category instanceof FlowCategory && $line->flow->category !== $category)) {
                continue;
            }
            $total = $total->plus($line->amount);
            $items[] = $this->undatedItem($line);
        }
        $what = $this->trans(FlowDirection::In === $direction ? 'cash_flow.table.in' : 'cash_flow.table.out');
        if ($category instanceof FlowCategory) {
            $what .= ' · '.$this->trans('cash_flow.category.'.$category->value);
        }

        return [
            'title' => $what.' · '.$this->trans('cash_flow.table.undated'),
            'total' => $this->money->shown($total),
            'items' => $items,
        ];
    }

    /**
     * An account as the page names it: its label, or its IBAN in groups of four.
     */
    public function accountName(FirmBankAccount $account): string
    {
        return '' !== $account->label() ? $account->label() : trim(chunk_split($account->iban(), 4, ' '));
    }

    /**
     * A day as the page writes it: "3 Dec", "3. 12." in Czech.
     */
    public function day(\DateTimeImmutable $day): string
    {
        return $this->pattern('dMMM', $day);
    }

    /**
     * The translation key of a flag: awaited reads "not yet paid" for money out
     * and "not yet received" for money in.
     */
    public static function flagKey(FlowFlag $flag, FlowDirection $direction): string
    {
        return 'cash_flow.flag.'.$flag->value.(FlowFlag::Awaited === $flag ? '_'.$direction->value : '');
    }

    /**
     * An item with the badge of how sure it is: a document, a schedule, a plan,
     * or an estimate in its own outlined badge, so an estimate never reads as a
     * document or a bank movement; what it comes from follows when it says more.
     *
     * A document, a recurring invoice or a planned item links to its record,
     * which opens in place in the sheet; a tax payment to its page. A document
     * moved by an expected day says its due day too, and a document gets the
     * small dialog that sets or changes the expected day, as the list under the
     * table had them (Float and Xero's expected payment date).
     *
     * @return array{subject: string, label: string, href: ?string, inPlace: bool, certainty: string, certaintyTone: string, source: ?string, day: string, due: ?string, flags: list<array{label: string, tone: string}>, amount: string, czk: ?string, expected: ?array{label: string, href: string}}
     */
    private function item(ForecastLine $line, string $view): array
    {
        $estimate = FlowCertainty::Estimate === $line->flow->certainty;
        $flags = [];
        // Awaited is past but not late, so it never reads as a warning.
        foreach ([[FlowFlag::Overdue, 'amber'], [FlowFlag::Awaited, 'gray'], [FlowFlag::ExpectedDate, 'amber'], [FlowFlag::NoDueDate, 'amber'], [FlowFlag::Estimated, 'amber']] as [$flag, $tone]) {
            // An estimate says so in its badge already.
            if ($line->flow->hasFlag($flag) && (!$estimate || FlowFlag::Estimated !== $flag)) {
                $flags[] = ['label' => $this->trans(self::flagKey($flag, $line->flow->direction)), 'tone' => $tone];
            }
        }
        $certainty = $this->trans('cash_flow.certainty.'.$line->flow->certainty->value);
        $source = $this->subjectName($line->flow->subject->type, $line->flow->certainty->value);

        $subject = $line->flow->subject;
        $moved = FlowCertainty::Document === $line->flow->certainty && $line->flow->hasFlag(FlowFlag::ExpectedDate);
        $record = self::RECORDS[$subject->type] ?? self::RECORDS[$subject->type.':'.$line->flow->direction->value] ?? null;
        $href = $this->href($subject->type, $subject->id, $record);
        $expected = null;
        if (FlowCertainty::Document === $line->flow->certainty) {
            $expected = [
                'label' => $this->trans($moved ? 'cash_flow.expected.action.change' : 'cash_flow.expected.action.set'),
                'href' => $this->urls->generate('app_cash_flow_expected', ['type' => $subject->type, 'id' => $subject->id] + (self::WEEKS === $view ? ['view' => $view] : [])),
            ];
        } elseif (isset(self::DAYS[$subject->type])) {
            // A planned invoice changes its day where it is planned, which moves it to its period.
            $day = $this->route(self::DAYS[$subject->type], ['id' => $subject->id, 'return' => $this->urls->generate('app_cash_flow', self::WEEKS === $view ? ['view' => $view] : [])]);
            $expected = null === $day ? null : ['label' => $this->trans('cash_flow.expected.action.change'), 'href' => $day];
        }

        return [
            'subject' => $subject->type.'-'.$subject->id,
            'label' => $line->flow->label,
            'href' => $href,
            'inPlace' => null !== $record && null !== $href,
            'certainty' => $certainty,
            'certaintyTone' => $estimate ? 'outline' : 'gray',
            // Only a document says more by its kind (an invoice, a received document); a schedule or a plan is named by its source already.
            'source' => FlowCertainty::Document === $line->flow->certainty && $source !== $certainty ? $source : null,
            'day' => $this->day($line->countedOn),
            'due' => $moved && $line->dueOn()->format('Y-m-d') !== $line->countedOn->format('Y-m-d') ? $this->trans('cash_flow.items.due', ['day' => $this->day($line->dueOn())]) : null,
            'flags' => $flags,
            'amount' => $this->money->shown($line->flow->amount),
            'czk' => $line->flow->amount->currency() === $line->amount->currency() ? null : $this->money->shown($line->amount),
            'expected' => $expected,
        ];
    }

    /**
     * An undated item: its day reads "No date", and the dialog of its own
     * module gives it one, which moves it into its period.
     *
     * @return array<string, mixed>
     */
    private function undatedItem(UndatedLine $line): array
    {
        $subject = $line->flow->subject;
        $record = self::RECORDS[$subject->type] ?? null;
        $day = self::DAYS[$subject->type] ?? null;
        $href = $this->href($subject->type, $subject->id, $record);
        $set = null === $day ? null : $this->route($day, ['id' => $subject->id, 'return' => $this->urls->generate('app_cash_flow')]);

        return [
            'subject' => $subject->type.'-'.$subject->id,
            'label' => $line->flow->label,
            'href' => $href,
            'inPlace' => null !== $record && null !== $href,
            'certainty' => $this->trans('cash_flow.certainty.'.$line->flow->certainty->value),
            'certaintyTone' => FlowCertainty::Estimate === $line->flow->certainty ? 'outline' : 'gray',
            'source' => null,
            'day' => $this->trans('cash_flow.table.undated'),
            'due' => null,
            'flags' => [],
            'amount' => $this->money->shown($line->flow->amount),
            'czk' => $line->flow->amount->currency() === $line->amount->currency() ? null : $this->money->shown($line->amount),
            'expected' => null === $set ? null : ['label' => $this->trans('cash_flow.expected.action.set'), 'href' => $set],
        ];
    }

    /**
     * A figure of the "No date" column, linking to its items when the caller may read one.
     *
     * @param array<string, string> $keep
     */
    private function undatedFigure(UndatedForecast $undated, FlowDirection $direction, ?FlowCategory $category, array $keep): ForecastFigure
    {
        $amount = null;
        foreach (FlowDirection::In === $direction ? $undated->inflows : $undated->outflows as $key => $sum) {
            if (!$category instanceof FlowCategory || $key === $category->value) {
                $amount = $amount instanceof Money ? $amount->plus($sum) : $sum;
            }
        }
        if (!$amount instanceof Money || $amount->isZero()) {
            return new ForecastFigure();
        }
        $readable = array_any($undated->lines, static fn (UndatedLine $line): bool => $line->flow->direction === $direction && (!$category instanceof FlowCategory || $line->flow->category === $category));
        $href = $readable ? $this->urls->generate('app_cash_flow_items', array_filter([
            'period' => self::UNDATED,
            'direction' => $direction->value,
            'category' => $category?->value,
        ], static fn (?string $value): bool => null !== $value) + $keep) : null;

        return new ForecastFigure($amount, $this->whole($amount), $href);
    }

    /**
     * Where an item is read: its record in place, a page of its own, or the
     * page of the record it belongs to; null when its module is not installed.
     */
    private function href(string $type, string $id, ?string $record): ?string
    {
        if (null !== $record) {
            return $this->route($record, ['id' => $id]);
        }
        if (isset(self::OWNER_PAGES[$type])) {
            return $this->route(self::OWNER_PAGES[$type], ['id' => $id]);
        }

        return $this->route(self::PAGES[$type] ?? null, []);
    }

    /**
     * The URL of a route of another module, or null when it is not installed.
     *
     * @param array<string, string> $parameters
     */
    private function route(?string $name, array $parameters): ?string
    {
        if (null === $name) {
            return null;
        }
        try {
            return $this->urls->generate($name, $parameters);
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * @param array<string, string> $keep
     */
    private function flowFigure(PeriodForecast $period, FlowDirection $direction, ?FlowCategory $category, array $keep): ForecastFigure
    {
        $flows = self::flows($period, $direction);
        $amount = null;
        foreach ($flows as $key => $sum) {
            if (!$category instanceof FlowCategory || $key === $category->value) {
                $amount = $amount instanceof Money ? $amount->plus($sum) : $sum;
            }
        }
        if (!$amount instanceof Money || $amount->isZero()) {
            return new ForecastFigure();
        }
        $readable = array_any($period->lines, static fn (ForecastLine $line): bool => $line->flow->direction === $direction && (!$category instanceof FlowCategory || $line->flow->category === $category));
        $href = $readable ? $this->urls->generate('app_cash_flow_items', array_filter([
            'period' => $period->period->key(),
            'direction' => $direction->value,
            'category' => $category?->value,
        ], static fn (?string $value): bool => null !== $value) + $keep) : null;

        return new ForecastFigure($amount, $this->whole($amount), $href);
    }

    /**
     * @return array<string, Money>
     */
    private static function flows(PeriodForecast $period, FlowDirection $direction): array
    {
        return FlowDirection::In === $direction ? $period->inflows : $period->outflows;
    }

    /**
     * Where today's balance comes from: the day of the balance entered by hand,
     * and whether the bank movements booked since then are in it.
     */
    private function origin(Forecast $forecast): string
    {
        if (!$forecast->balanceAsOf instanceof \DateTimeImmutable) {
            return $this->trans('cash_flow.kpi.today_none');
        }
        $banked = array_any($forecast->accounts, static fn (AccountOpening $account): bool => null !== $account->source);

        return $this->trans($banked ? 'cash_flow.kpi.today_banked' : 'cash_flow.kpi.today_entered', ['day' => $this->day($forecast->balanceAsOf)]);
    }

    private function periodLabel(PeriodForecast $period): string
    {
        return PeriodKind::Week === $period->period->kind
            ? $this->day($period->period->start)
            : $this->pattern('MMMy', $period->period->start);
    }

    /**
     * A period under its column: the day a week starts, or the month, short,
     * with its year on the first column and on January ("Nov 26", "Dec", "Jan 27"),
     * short enough for its column in Czech too ("lis 26").
     */
    private function shortLabel(PeriodForecast $period, bool $first): string
    {
        $start = $period->period->start;
        if (PeriodKind::Week === $period->period->kind) {
            return $this->day($start);
        }

        $month = $this->pattern('MMM', $start);

        return $first || '1' === $start->format('n') ? $month."\u{a0}".$start->format('y') : $month;
    }

    /**
     * A column's first line: the week's number ("Week 47") or the month alone
     * ("November", cs "listopad").
     */
    private function columnLabel(PeriodForecast $period): string
    {
        $start = $period->period->start;

        return PeriodKind::Week === $period->period->kind
            ? $this->trans('cash_flow.table.week', ['week' => (int) $start->format('W')])
            : $this->pattern('LLLL', $start);
    }

    /**
     * A column's second line: the days of a week, or of a month shorter than
     * its month such as the first one, which starts today ("Nov 19–30",
     * cs "19.–30. 11."); the year of a whole month.
     */
    private function columnDetail(PeriodForecast $period): string
    {
        $start = $period->period->start;
        $end = $period->period->end;
        if (PeriodKind::Month === $period->period->kind
            && '01' === $start->format('d')
            && $end->format('Y-m-d') === $start->modify('last day of this month')->format('Y-m-d')) {
            return $this->pattern('y', $start);
        }
        if ($start->format('Y-m') !== $end->format('Y-m')) {
            return $this->trans('cash_flow.table.range', ['from' => $this->day($start), 'to' => $this->day($end)]);
        }

        return $this->trans('cash_flow.table.days', [
            'from' => (int) $start->format('j'),
            'to' => (int) $end->format('j'),
            'month' => $start,
        ]);
    }

    private function subjectName(string $type, string $certainty): string
    {
        $key = 'cash_flow.subject.'.$type;
        $name = $this->translator->trans($key);

        return $name !== $key ? $name : $this->trans('cash_flow.certainty.'.$certainty);
    }

    private function sourceName(string $source): string
    {
        $key = 'cash_flow.source.'.str_replace(['.', '-'], '_', $source);
        $name = $this->translator->trans($key);

        return $name !== $key ? $name : $source;
    }

    /**
     * The weeks of a forecast without the months after them. The first day
     * under the minimum is kept when it falls in the weeks, and so is the
     * lowest point; a lowest point after them is found again within the weeks,
     * by the balance at the end of each day as Forecasts::of() finds it.
     */
    private function weeksOnly(Forecast $forecast): Forecast
    {
        $periods = array_values(array_filter($forecast->periods, static fn (PeriodForecast $period): bool => PeriodKind::Week === $period->period->kind));
        if ([] === $periods) {
            return $forecast;
        }
        $end = $periods[array_key_last($periods)]->period->end;
        $shortfallOn = $forecast->shortfallOn instanceof \DateTimeImmutable && $forecast->shortfallOn <= $end ? $forecast->shortfallOn : null;
        // The lowest of the whole horizon is the lowest of the weeks when it falls in them.
        if ($forecast->lowestOn <= $end) {
            return $this->withPeriods($forecast, $periods, $forecast->lowest, $forecast->lowestOn, $shortfallOn);
        }
        $running = $periods[0]->opening;
        $lowest = $running;
        $lowestOn = $forecast->from;
        foreach ($periods as $period) {
            foreach ($period->lines as $index => $line) {
                $running = $running->plus($line->signed());
                $next = $period->lines[$index + 1] ?? null;
                if ($next instanceof ForecastLine && $next->countedOn->format('Y-m-d') === $line->countedOn->format('Y-m-d')) {
                    continue;
                }
                if ($running->minor() < $lowest->minor()) {
                    $lowest = $running;
                    $lowestOn = $line->countedOn;
                }
            }
            // The lines the caller may not read still move the balance; the closing holds them.
            $running = $period->closing;
        }

        return $this->withPeriods($forecast, $periods, $lowest, $lowestOn, $shortfallOn);
    }

    /**
     * @param list<PeriodForecast> $periods
     */
    private function withPeriods(Forecast $forecast, array $periods, Money $lowest, \DateTimeImmutable $lowestOn, ?\DateTimeImmutable $shortfallOn): Forecast
    {
        return new Forecast(
            $forecast->today,
            $forecast->from,
            $forecast->opening,
            $forecast->accounts,
            $forecast->balanceAsOf,
            $forecast->stale,
            $periods,
            $lowest,
            $lowestOn,
            $forecast->minimum,
            $shortfallOn,
            $forecast->unavailableSources,
            $forecast->unavailableRates,
            $forecast->restrictedSources,
            $forecast->certainties,
            $forecast->text,
            $forecast->undated,
            $forecast->scenarioId,
            array_map(static fn (ScenarioSeries $series): ScenarioSeries => self::seriesOf($series, $periods), $forecast->comparisons),
        );
    }

    /**
     * Another scenario over the weeks only: its end is the closing of the last week, and its lowest point the one
     * it had when that falls in the weeks, else the lowest closing of a week, on that week's last day.
     *
     * @param list<PeriodForecast> $periods the weeks kept
     */
    private static function seriesOf(ScenarioSeries $series, array $periods): ScenarioSeries
    {
        $closings = \array_slice($series->closings, 0, \count($periods));
        $lastPeriod = $periods[\count($periods) - 1] ?? null;
        if (!$lastPeriod instanceof PeriodForecast || \count($closings) === \count($series->closings)) {
            return $series;
        }
        $last = $lastPeriod->period->end;
        $end = $closings[\count($closings) - 1] ?? $series->end;
        $shortfallOn = $series->shortfallOn instanceof \DateTimeImmutable && $series->shortfallOn <= $last ? $series->shortfallOn : null;
        if ($series->lowestOn <= $last) {
            return new ScenarioSeries($series->scenarioId, $closings, $series->lowest, $series->lowestOn, $shortfallOn, $end);
        }
        $lowest = $end;
        $lowestOn = $last;
        foreach ($closings as $index => $closing) {
            if ($closing->minor() < $lowest->minor()) {
                $lowest = $closing;
                $lowestOn = ($periods[$index] ?? $lastPeriod)->period->end;
            }
        }

        return new ScenarioSeries($series->scenarioId, $closings, $lowest, $lowestOn, $shortfallOn, $end);
    }

    /**
     * @param array<string, Money> $flows by category
     */
    private function total(array $flows, Money $zeroOf): Money
    {
        return array_reduce($flows, static fn (Money $sum, Money $flow): Money => $sum->plus($flow), Money::ofMinor(0, $zeroOf->currency()));
    }

    /**
     * Whole units, rounded half away from zero, as whole() writes them.
     */
    private function units(Money $money): int
    {
        $minor = $money->minor();
        $factor = MoneyFormat::factor($money->currency());

        return intdiv(abs($minor) + intdiv($factor, 2), $factor) * ($minor < 0 ? -1 : 1);
    }

    /**
     * Whole crowns, as a forecast is read: "48 176 Kč".
     */
    private function whole(Money $money): string
    {
        $units = $this->units($money);
        $formatter = new \NumberFormatter($this->locales->getLocale(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 0);

        return \sprintf("%s\u{a0}%s", $formatter->format($units, \NumberFormatter::TYPE_INT64), $this->money->unit($money->currency()));
    }

    private function pattern(string $skeleton, \DateTimeImmutable $day): string
    {
        $locale = $this->locales->getLocale();
        $pattern = new \IntlDatePatternGenerator($locale)->getBestPattern($skeleton);
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $day->getTimezone(), null, false === $pattern ? 'd MMM' : $pattern);
        $text = $formatter->format($day);

        return false === $text ? $day->format('Y-m-d') : $text;
    }

    /**
     * @param array<string, string|int|\DateTimeInterface> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters);
    }
}

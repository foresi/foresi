<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Ui\Screen;

use Foresi\Shared\Application\Format\MoneyText;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;
use Foresi\TaxesAndContributions\Application\View\MethodComparisonLists;
use Foresi\TaxesAndContributions\Application\View\TaxSummaryLists;
use Foresi\TaxesAndContributions\Contract\AmountKind;
use Foresi\TaxesAndContributions\Contract\CreditLine;
use Foresi\TaxesAndContributions\Contract\DuePayment;
use Foresi\TaxesAndContributions\Contract\EstimateView;
use Foresi\TaxesAndContributions\Contract\ExpenseMethod;
use Foresi\TaxesAndContributions\Contract\FlatRateResult;
use Foresi\TaxesAndContributions\Contract\ForecastCertainty;
use Foresi\TaxesAndContributions\Contract\ForecastView;
use Foresi\TaxesAndContributions\Contract\MethodResult;
use Foresi\TaxesAndContributions\Contract\PossibleDuplicate;
use Foresi\TaxesAndContributions\Contract\RegimeResult;
use Foresi\TaxesAndContributions\Contract\Step;
use Foresi\TaxesAndContributions\Contract\SwitchAdjustment;
use Foresi\TaxesAndContributions\Contract\Totals;
use Foresi\TaxesAndContributions\Infrastructure\Column\ComparisonRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\PaymentRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\SummaryRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxFigure;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxForecastRow;
use Foresi\TaxesAndContributions\Integration\Ui\Controller\TaxesController;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the Taxes and contributions page shows: the year tabs, what the owner
 * keeps with one expense method, the payments as they fall due, the methods
 * side by side, the credits, and
 * the steps of each number as the side sheet lists them. Every text is
 * translated by its key; the English sentences of the regime are for the API.
 */
final readonly class TaxesScreen
{
    /**
     * Every figure in the order of the summary: the levies close the levies, the child bonus comes
     * back after them; the flat rate only in a year that has it.
     */
    private const array SUMMARY = ['income', 'costs', 'social', 'health', 'sickness', 'income_tax', 'flat_rate', 'levies', 'child_bonus', 'take_home'];

    /** How Ui:DataTable draws each row of the summary (DataTable::KINDS); the rest are plain. */
    private const array KINDS = ['social' => 'detail', 'health' => 'detail', 'sickness' => 'detail', 'income_tax' => 'detail', 'flat_rate' => 'detail', 'levies' => 'subtotal', 'take_home' => 'total'];

    /** The steps a number of the page opens: its own, or the ones it is made of. */
    public const array CHAINS = [
        Step::PROFIT => [Step::PROFIT],
        Step::SOCIAL => [Step::SOCIAL],
        Step::HEALTH => [Step::HEALTH],
        Step::SICKNESS => [Step::SICKNESS],
        Step::INCOME_TAX => [Step::TAX_BASE, Step::INCOME_TAX, Step::CREDITS, Step::CHILD_BENEFIT],
        Step::CHILD_BENEFIT => [Step::CHILD_BENEFIT],
        Step::FLAT_RATE => [Step::FLAT_RATE],
        self::ALL => Step::KEYS,
    ];

    /** The whole calculation: what the levies and the take-home are made of. */
    public const string ALL = 'all';

    /** The number of each row and the steps it opens. */
    private const array OPENS = [
        'income' => Step::PROFIT,
        'costs' => Step::PROFIT,
        'profit' => Step::PROFIT,
        'social' => Step::SOCIAL,
        'health' => Step::HEALTH,
        'sickness' => Step::SICKNESS,
        'income_tax' => Step::INCOME_TAX,
        'child_bonus' => Step::CHILD_BENEFIT,
        'flat_rate' => Step::FLAT_RATE,
        'levies' => self::ALL,
        'take_home' => self::ALL,
    ];

    /** The badge of each state of a payment: a fact paid, an expectation, or late. */
    private const array STATE_TONES = [DuePayment::STATE_PAID => 'green', DuePayment::STATE_EXPECTED => 'outline', DuePayment::STATE_OVERDUE => 'red'];

    /** Inputs that are a rate in per cent. */
    private const array PERCENT_INPUTS = ['rate', 'higher_rate', 'lump_sum_rate'];

    public function __construct(
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private MoneyText $money,
        private LocaleSwitcher $locales,
    ) {
    }

    /**
     * Last year, this year and next year, as Ui:Tabs takes them.
     *
     * @return list<array{label: string, href: string, active: bool}>
     */
    public function tabs(int $selected, int $thisYear): array
    {
        return array_map(fn (int $year): array => [
            'label' => (string) $year,
            'href' => $this->urls->generate(TaxesController::ROUTE, ['year' => $year]),
            'active' => $year === $selected,
        ], [$thisYear - 1, $thisYear, $thisYear + 1]);
    }

    /**
     * What the owner keeps to date with the method chosen in the profile, or
     * the cheaper one when none is chosen; null when neither "to date" nor the
     * year end has a result.
     *
     * The year end beside it uses the same method, and its numbers open the
     * steps of the year end. Next year has a year end only: its rows have no
     * "to date" figure, and the method follows the year end.
     *
     * The flat-rate tax has its own row in a year with flat-rate months.
     *
     * @return ?array{method: string, why: string, rows: list<SummaryRow>, toDate: bool, yearEnd: bool}
     */
    public function summary(EstimateView $estimate, ?ExpenseMethod $chosen): ?array
    {
        $toDate = $estimate->toDate;
        $base = $toDate ?? $estimate->yearEnd;
        if (!$base instanceof RegimeResult) {
            return null;
        }
        $result = $this->shown($base, $chosen);
        $shownToDate = $toDate instanceof RegimeResult ? $result : null;
        $yearEnd = $estimate->yearEnd instanceof RegimeResult ? $this->shown($estimate->yearEnd, $result->method) : null;
        $rows = [];
        $flatRate = $toDate?->flatRate instanceof FlatRateResult || $estimate->yearEnd?->flatRate instanceof FlatRateResult;
        foreach (self::SUMMARY as $key) {
            if ('flat_rate' === $key && !$flatRate) {
                continue;
            }
            $rows[] = new SummaryRow(
                $key,
                $this->trans('taxes.page.row.'.$key),
                self::KINDS[$key] ?? null,
                $shownToDate instanceof MethodResult ? new TaxFigure($this->total($shownToDate->totals, $key), $this->stepsHref($estimate->year, $shownToDate->method, self::OPENS[$key])) : null,
                $yearEnd instanceof MethodResult ? new TaxFigure($this->total($yearEnd->totals, $key), $this->stepsHref($estimate->year, $yearEnd->method, self::OPENS[$key], true)) : null,
            );
        }

        return [
            'method' => $this->methodLabel($result->method),
            'why' => $this->trans($result->method === $chosen ? 'taxes.page.summary.chosen' : 'taxes.page.summary.cheaper'),
            'rows' => $rows,
            'toDate' => $shownToDate instanceof MethodResult,
            'yearEnd' => $yearEnd instanceof MethodResult,
        ];
    }

    /**
     * The rows of the summary a filter and the search keep, closed by the levies and what the owner
     * keeps (docs/design/list-pages.md, rule 11). With every figure kept they are the estimate's own and
     * open their steps; with some, they add up those kept, as the estimate adds them, open nothing and
     * say they are of the rows shown. A hidden column never changes them.
     *
     * @param list<SummaryRow> $kept the figures kept, in their order, without the levies and the take-home
     * @param list<SummaryRow> $rows every row of the summary
     *
     * @return list<SummaryRow>
     */
    public function withTotals(array $kept, array $rows): array
    {
        if ([] === $kept) {
            return [];
        }
        $figures = array_values(array_filter($rows, static fn (SummaryRow $row): bool => !\in_array($row->key, ['levies', 'take_home'], true)));
        if (\count($kept) === \count($figures)) {
            return $rows;
        }
        $levies = array_values(array_filter($kept, static fn (SummaryRow $row): bool => \in_array($row->key, TaxSummaryLists::LEVIES, true)));
        $leviesRow = new SummaryRow('levies', $this->trans('taxes.page.row.levies_shown'), 'subtotal', $this->sum($levies, 'toDate'), $this->sum($levies, 'yearEnd'));
        $kept = [...array_values(array_filter($kept, static fn (SummaryRow $row): bool => 'child_bonus' !== $row->key)), ...([] === $levies ? [] : [$leviesRow]), ...array_values(array_filter($kept, static fn (SummaryRow $row): bool => 'child_bonus' === $row->key))];
        $kept[] = new SummaryRow('take_home', $this->trans('taxes.page.row.take_home_shown'), 'total', $this->takeHome($kept, 'toDate'), $this->takeHome($kept, 'yearEnd'));

        return $kept;
    }

    /**
     * A figure of the page as Ui:DataTable shows it: its amount, a link to its steps in the side sheet
     * when it has them, named in full for a screen reader.
     *
     * @return array<string, mixed>
     */
    public function figure(?TaxFigure $figure, bool $yearEnd): array
    {
        if (!$figure instanceof TaxFigure) {
            return ['figure' => ''];
        }
        $text = $this->amount($figure->amount);

        return null === $figure->href ? ['figure' => $text] : [
            'figure' => $text,
            'href' => $figure->href,
            'opens' => 'sheet',
            'label' => $text.' '.$this->trans($yearEnd ? 'taxes.page.open_steps_year_end' : 'taxes.page.open_steps'),
        ];
    }

    /**
     * The header of the year end: its name, and "forecast" under it while the forecast counts.
     *
     * @return array{string, string}
     */
    public function yearEndHeader(bool $forecast): array
    {
        return [$this->trans('taxes.page.summary.year_end'), $forecast ? $this->trans('taxes.page.summary.forecast') : ''];
    }

    /**
     * The header of a method compared: its name, and "cheaper" under the cheaper one.
     *
     * @return array{string, string}
     */
    public function methodHeader(ExpenseMethod $method, bool $cheaper): array
    {
        return [$this->methodLabel($method), $cheaper ? $this->trans('taxes.page.comparison.cheaper') : ''];
    }

    /**
     * The expense methods side by side, the cheaper marked, with the
     * break-even sentence; null with fewer than two methods.
     *
     * @return ?array{sentence: ?string, methods: array<string, bool>, rows: list<ComparisonRow>}
     */
    public function comparison(EstimateView $estimate): ?array
    {
        $toDate = $estimate->toDate;
        if (!$toDate instanceof RegimeResult || \count($toDate->methods) < 2) {
            return null;
        }
        $methods = [];
        foreach ($toDate->methods as $result) {
            $methods[$result->method->value] = $result->method === $toDate->cheaperMethod;
        }
        $rows = [];
        foreach (MethodComparisonLists::ROWS as $key) {
            $figures = [];
            foreach ($toDate->methods as $result) {
                $figures[$result->method->value] = new TaxFigure($this->total($result->totals, $key), $this->stepsHref($estimate->year, $result->method, self::OPENS[$key]));
            }
            $rows[] = new ComparisonRow($key, $this->trans('taxes.page.row.'.$key), 'take_home' === $key ? 'total' : null, $figures);
        }

        return ['sentence' => $this->breakEven($toDate), 'methods' => $methods, 'rows' => $rows];
    }

    /**
     * The forecast part of the year end by certainty, as the records count
     * it: income and costs of the open documents, the recurring invoices and
     * the plans, with what the forecast could not split; null without one.
     *
     * @return ?array{rows: list<TaxForecastRow>, notes: list<string>}
     */
    public function forecast(EstimateView $estimate): ?array
    {
        $forecast = $estimate->forecast;
        if (!$forecast instanceof ForecastView) {
            return null;
        }
        $rows = array_map(fn (ForecastCertainty $certainty): TaxForecastRow => new TaxForecastRow(
            $certainty->value,
            $this->trans('taxes.page.forecast.certainty.'.$certainty->value),
            $forecast->totalOfCertainty($certainty, AmountKind::Income)->counted,
            $forecast->totalOfCertainty($certainty, AmountKind::Cost)->counted,
        ), ForecastCertainty::cases());

        return ['rows' => $rows, 'notes' => $this->notes('flag', $forecast->flags)];
    }

    /**
     * The payments of the year by due day, each with its state: expected,
     * paid on the day the bank booked it, or overdue. An overpayment comes in.
     *
     * @return list<PaymentRow>
     */
    public function payments(EstimateView $estimate): array
    {
        return array_map(fn (DuePayment $payment): PaymentRow => new PaymentRow(
            $payment->key(),
            $payment->dueOn,
            $this->date($payment->dueOn),
            $this->trans('taxes.flow.'.$payment->kind, ['authority' => $this->trans('taxes.authority.'.$payment->authority->value), 'period' => $payment->periodLabel()]),
            $payment->amount,
            ($payment->comesIn() ? '+' : '').$this->amount($payment->amount),
            $payment->state,
            $payment->paidOn instanceof \DateTimeImmutable
                ? $this->trans('taxes.page.payments.paid_on', ['day' => $this->date($payment->paidOn)])
                : $this->trans('taxes.page.payments.state.'.$payment->state),
            self::STATE_TONES[$payment->state] ?? 'gray',
        ), $estimate->payments);
    }

    /**
     * The adjustment of the year before for a change of the expense method,
     * as one sentence with its amounts, or null without one. It is a warning
     * of its own, never a row of the totals.
     */
    public function switchAdjustment(EstimateView $estimate): ?string
    {
        $switch = ($estimate->yearEnd ?? $estimate->toDate)?->switchAdjustment;
        if (!$switch instanceof SwitchAdjustment) {
            return null;
        }
        $into = ExpenseMethod::tryFrom($switch->into);

        return $this->trans($switch->tax->isNegative() || $switch->tax->isZero() ? 'taxes.page.switch.lower' : 'taxes.page.switch.text', [
            'from' => $this->methodLabel($switch->from),
            'into' => $into instanceof ExpenseMethod ? $this->methodLabel($into) : $this->trans('taxes.page.switch.flat_rate'),
            'year' => $switch->adjustedYear,
            'day' => $this->date($switch->openOn),
            'receivables' => $this->amount($switch->receivables),
            'payables' => $this->amount($switch->payables),
            'change' => $this->amount($switch->baseChange),
            'tax' => $this->amount(Money::ofMinor(abs($switch->tax->minor()), $switch->tax->currency())),
            'due' => $this->date($switch->dueOn),
        ]);
    }

    /**
     * The planned items of Cash flow that the payments may count twice (B5),
     * each with where the owner ends it.
     *
     * @return list<array{name: string, href: ?string}>
     */
    public function duplicates(EstimateView $estimate): array
    {
        return array_map(static fn (PossibleDuplicate $item): array => ['name' => $item->name, 'href' => $item->url], $estimate->possibleDuplicates);
    }

    /**
     * Each credit of the rule set, claimed or not, with what it gives and who
     * may claim it.
     *
     * @return list<array{key: string, label: string, claimed: bool, amount: ?string, explanation: string}>
     */
    public function credits(EstimateView $estimate): array
    {
        return array_map(fn (CreditLine $credit): array => [
            'key' => $credit->key,
            'label' => $this->known('taxes.page.credit.'.$credit->key.'.label', $credit->key),
            'claimed' => $credit->claimed,
            'amount' => $credit->claimed ? $this->amount($credit->amount) : null,
            'explanation' => $this->known('taxes.page.credit.'.$credit->key.'.explanation', $credit->explanation, $this->amountsIn($credit->explanation)),
        ], $estimate->toDate->credits ?? []);
    }

    /**
     * What the estimate says beside its numbers, translated by key: the
     * warnings, the points not yet verified and the known gaps.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    public function notes(string $kind, array $keys): array
    {
        return array_map(fn (string $key): string => $this->known('taxes.page.'.$kind.'.'.$key, $key), $keys);
    }

    /**
     * The foot of the page: the rules of which year it counts with and how
     * sure they are, and what is not verified or not counted yet.
     *
     * @return array{rules: ?string, unverified: list<string>, gaps: list<string>}
     */
    public function footer(EstimateView $estimate): array
    {
        $result = $estimate->toDate ?? $estimate->yearEnd;

        return [
            'rules' => $result instanceof RegimeResult ? $this->trans('taxes.page.footer.rules', ['year' => $result->ruleYear, 'status' => $result->rules->value]) : null,
            'unverified' => $this->notes('unverified', $estimate->unverified),
            'gaps' => $this->notes('gap', $estimate->knownGaps),
        ];
    }

    public function stepsTitle(string $chain, ExpenseMethod $method, bool $yearEnd = false): string
    {
        return $this->trans($yearEnd ? 'taxes.page.steps.title_year_end' : 'taxes.page.steps.title', ['item' => $this->trans('taxes.page.chain.'.$chain), 'method' => $this->methodLabel($method)]);
    }

    /**
     * The steps of one method, as the sheet lists them; a step the method
     * does not have, such as the flat rate of an ordinary year, is left out.
     *
     * @param list<string> $keys
     *
     * @return list<array{key: string, title: string, input: list<array{label: string, value: string}>, rule: string, source: string, result: string}>
     */
    public function steps(MethodResult $result, array $keys): array
    {
        return array_map(function (string $key) use ($result): array {
            $step = $result->step($key);
            $input = [];
            foreach ($step->input as $name => $value) {
                $input[] = ['label' => $this->known('taxes.page.input.'.$name, $name), 'value' => $this->inputValue($name, $value)];
            }

            return [
                'key' => $key,
                'title' => $this->trans('taxes.page.step.'.$key.'.title'),
                'input' => $input,
                // A levy the flat-rate tax covers in a year of flat-rate months only says so.
                'rule' => isset($step->input['flat_rate_months']) ? $this->trans('taxes.page.step.flat_rate.covered') : $this->trans('taxes.page.step.'.$key.'.rule', $this->ruleArguments($step)),
                'source' => $step->sourceUrl,
                'result' => $this->decimal($step->result),
            ];
        }, array_values(array_filter($keys, $result->hasStep(...))));
    }

    private function shown(RegimeResult $toDate, ?ExpenseMethod $chosen): MethodResult
    {
        foreach ([$chosen, $toDate->cheaperMethod] as $method) {
            foreach ($toDate->methods as $result) {
                if ($method === $result->method) {
                    return $result;
                }
            }
        }

        return $toDate->methods[0];
    }

    /**
     * What the owner keeps of some rows, as the estimate counts it: the income less the costs and the
     * levies, with the child bonus back; null when none of them has a figure in the column.
     *
     * @param list<SummaryRow>   $rows
     * @param 'toDate'|'yearEnd' $column
     */
    private function takeHome(array $rows, string $column): ?TaxFigure
    {
        $amount = null;
        foreach ($rows as $row) {
            $figure = $row->figure($column);
            if (!$figure instanceof TaxFigure || 'levies' === $row->key) {
                continue;
            }
            $amount ??= Money::ofMinor(0, $figure->amount->currency());
            $amount = \in_array($row->key, ['costs', ...TaxSummaryLists::LEVIES], true) ? $amount->minus($figure->amount) : $amount->plus($figure->amount);
        }

        return $amount instanceof Money ? new TaxFigure($amount) : null;
    }

    /**
     * The sum of a column of some rows; null when none of them has a figure there.
     *
     * @param list<SummaryRow>   $rows
     * @param 'toDate'|'yearEnd' $column
     */
    private function sum(array $rows, string $column): ?TaxFigure
    {
        $amount = null;
        foreach ($rows as $row) {
            $figure = $row->figure($column);
            if ($figure instanceof TaxFigure) {
                $amount = $amount?->plus($figure->amount) ?? $figure->amount;
            }
        }

        return $amount instanceof Money ? new TaxFigure($amount) : null;
    }

    private function total(Totals $totals, string $key): Money
    {
        return match ($key) {
            'income' => $totals->income,
            'costs' => $totals->costs,
            'profit' => $totals->profit,
            'social' => $totals->social,
            'health' => $totals->health,
            'sickness' => $totals->sickness,
            'income_tax' => $totals->incomeTax,
            'child_bonus' => $totals->childBonus,
            'flat_rate' => $totals->flatRate,
            'levies' => $totals->levies,
            default => $totals->takeHome,
        };
    }

    /**
     * "Actual costs would cost as much as the 60 % lump sum with 700,000 CZK
     * more of them", or that they already cost less.
     */
    private function breakEven(RegimeResult $toDate): ?string
    {
        if (!$toDate->breakEven instanceof Money) {
            return null;
        }
        $lump = null;
        foreach ($toDate->methods as $result) {
            if (ExpenseMethod::Actual !== $result->method && (null === $lump || $result->totals->takeHome->minor() > $lump->totals->takeHome->minor())) {
                $lump = $result;
            }
        }
        if (null === $lump) {
            return null;
        }
        $method = $this->methodLabel($lump->method);

        return $toDate->breakEven->minor() > 0
            ? $this->trans('taxes.page.comparison.break_even', ['amount' => $this->amount($toDate->breakEven), 'method' => $method])
            : $this->trans('taxes.page.comparison.actual_cheaper', ['method' => $method]);
    }

    private function stepsHref(int $year, ExpenseMethod $method, string $chain, bool $yearEnd = false): string
    {
        $parameters = ['year' => $year, 'method' => $method->value, 'step' => $chain];

        return $this->urls->generate(TaxesController::ROUTE.'_steps', $yearEnd ? [...$parameters, 'part' => TaxesController::YEAR_END] : $parameters);
    }

    /**
     * The arguments the translated rule of a step names, from the step's own
     * input, so its numbers are those of the rule set.
     *
     * @return array<string, string>
     */
    private function ruleArguments(Step $step): array
    {
        $input = $step->input;

        return [
            'method' => ExpenseMethod::Actual->value === ($input['method'] ?? null) ? 'actual' : 'lump',
            'counted' => isset($input['base']) ? 'yes' : 'no',
            'rate' => isset($input['lump_sum_rate']) ? $this->percent($input['lump_sum_rate']) : $this->percent($input['rate'] ?? '0'),
            'higher' => $this->percent($input['higher_rate'] ?? '0'),
            'cap' => $this->decimal($input['lump_sum_cap'] ?? '0'),
            'threshold' => $this->decimal($input['threshold'] ?? '0'),
        ];
    }

    private function inputValue(string $name, string $value): string
    {
        if (\in_array($name, self::PERCENT_INPUTS, true)) {
            return $this->percent($value);
        }
        if ('method' === $name) {
            return $this->methodLabel(ExpenseMethod::tryFrom($value) ?? ExpenseMethod::Actual);
        }
        if (\in_array($value, ['yes', 'no', 'voluntary'], true)) {
            return $this->trans('taxes.page.'.$value);
        }

        return (string) preg_replace_callback('/-?\d+\.\d{2}\b/', fn (array $match): string => $this->decimal($match[0]), $value);
    }

    /**
     * The amounts of a regime's English sentence ("30,840 CZK"), in their
     * order, for its translation as amount1, amount2 and so on.
     *
     * @return array<string, string>
     */
    private function amountsIn(string $sentence): array
    {
        preg_match_all('/(\d{1,3}(?:,\d{3})*) CZK/', $sentence, $matches);
        $arguments = [];
        foreach ($matches[1] as $index => $number) {
            $arguments['amount'.($index + 1)] = $this->decimal(str_replace(',', '', $number).'.00');
        }

        return $arguments;
    }

    private function decimal(string $value): string
    {
        return $this->amount(Money::of($value, Currency::of('CZK')));
    }

    /**
     * Whole crowns when there are no hellers, "128 480 Kč"; else exact.
     */
    public function amount(Money $money): string
    {
        $factor = MoneyFormat::factor($money->currency());
        if (0 !== $money->minor() % $factor) {
            return $this->money->shown($money);
        }
        $formatter = new \NumberFormatter($this->locales->getLocale(), \NumberFormatter::DECIMAL);

        return \sprintf("%s\u{a0}%s", $formatter->format(intdiv($money->minor(), $factor), \NumberFormatter::TYPE_INT64), $this->money->unit($money->currency()));
    }

    /**
     * A day as the locale writes it in full, "8. 1. 2027".
     */
    private function date(\DateTimeImmutable $day): string
    {
        $formatter = new \IntlDateFormatter($this->locales->getLocale(), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, $day->getTimezone());

        return (string) $formatter->format($day);
    }

    private function percent(string $value): string
    {
        $formatter = new \NumberFormatter($this->locales->getLocale(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);

        return \sprintf("%s\u{a0}%%", $formatter->format((float) $value));
    }

    private function methodLabel(ExpenseMethod $method): string
    {
        return $this->trans('taxes.method.'.$method->value);
    }

    /**
     * The translation of a key the regime may extend, or the fallback when
     * the screen does not know it yet.
     *
     * @param array<string, string> $parameters
     */
    private function known(string $key, string $fallback, array $parameters = []): string
    {
        $text = $this->trans($key, $parameters);

        return $text === $key ? $fallback : $text;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters);
    }
}

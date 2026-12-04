<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\TaxesAndContributions\Infrastructure\Screen;

use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\TaxesAndContributions\Contract\ExpenseMethod;
use Foresi\TaxesAndContributions\Infrastructure\Column\SummaryRow;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxFigure;
use Foresi\TaxesAndContributions\Infrastructure\Screen\TaxesScreen;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The totals of the summary a filter keeps some rows of, and the cells and headers of the page's
 * lists (docs/design/list-pages.md, rule 11).
 */
final class TaxesScreenTest extends KernelTestCase
{
    private TaxesScreen $screen;

    protected function setUp(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');
        $this->screen = self::getContainer()->get(TaxesScreen::class);
    }

    public function testEveryFigureKeptKeepsTheEstimatesOwnTotals(): void
    {
        $rows = $this->rows();
        $figures = array_values(array_filter($rows, static fn (SummaryRow $row): bool => !\in_array($row->key, ['levies', 'take_home'], true)));

        self::assertSame($rows, $this->screen->withTotals($figures, $rows));
        self::assertSame([], $this->screen->withTotals([], $rows));
    }

    public function testSomeFiguresKeptAddUpTheirOwnLeviesAndWhatTheOwnerKeeps(): void
    {
        $rows = $this->rows();
        $kept = $this->only($rows, ['income', 'costs', 'social', 'income_tax', 'child_bonus']);

        $shown = $this->screen->withTotals($kept, $rows);

        self::assertSame(['income', 'costs', 'social', 'income_tax', 'levies', 'child_bonus', 'take_home'], array_map(static fn (SummaryRow $row): string => $row->key, $shown));
        $levies = $shown[4];
        self::assertSame('Levies of the rows shown', $levies->label);
        self::assertSame('subtotal', $levies->kind);
        self::assertSame(['230000', '2300000'], $this->minors($levies));
        self::assertNull($levies->toDate?->href);
        $takeHome = $shown[6];
        self::assertSame('You keep of the rows shown', $takeHome->label);
        self::assertSame('total', $takeHome->kind);
        // 10,000 income − 3,000 costs − 1,000 social − 1,300 income tax + 500 child bonus, the levies row not counted again.
        self::assertSame(['520000', '5200000'], $this->minors($takeHome));
        self::assertNull($takeHome->yearEnd?->href);
    }

    public function testNoLevyKeptHasNoLeviesAndAColumnWithoutFiguresHasNoTotal(): void
    {
        $czk = Currency::from('CZK');
        $income = new SummaryRow('income', 'Income', null, null, new TaxFigure(Money::of('100', $czk)));
        $bonus = new SummaryRow('child_bonus', 'Child bonus', null, null, new TaxFigure(Money::of('5', $czk)));
        $social = new SummaryRow('social', 'Social', 'detail', null, null);
        $rows = [$income, $social, $bonus, new SummaryRow('levies', 'Levies', 'subtotal', null, null), new SummaryRow('take_home', 'You keep', 'total', null, null)];

        $shown = $this->screen->withTotals([$income, $bonus], $rows);
        self::assertSame(['income', 'child_bonus', 'take_home'], array_map(static fn (SummaryRow $row): string => $row->key, $shown));
        self::assertNull($shown[2]->toDate);
        self::assertSame(10500, $shown[2]->yearEnd?->amount->minor());

        $shown = $this->screen->withTotals([$social], $rows);
        self::assertSame(['social', 'levies', 'take_home'], array_map(static fn (SummaryRow $row): string => $row->key, $shown));
        self::assertNull($shown[1]->toDate);
        self::assertNull($shown[1]->yearEnd);
        self::assertNull($shown[2]->yearEnd);
    }

    public function testAFigureOpensItsStepsOnlyWhenItHasThem(): void
    {
        $amount = Money::of('1000', Currency::from('CZK'));
        $text = $this->screen->amount($amount);

        self::assertSame(['figure' => ''], $this->screen->figure(null, false));
        self::assertSame(['figure' => $text], $this->screen->figure(new TaxFigure($amount), true));
        self::assertSame(['figure' => $text, 'href' => '/steps', 'opens' => 'sheet', 'label' => $text.' – show how it is computed'], $this->screen->figure(new TaxFigure($amount, '/steps'), false));
        self::assertSame($text.' – show how the year end is computed', $this->screen->figure(new TaxFigure($amount, '/steps'), true)['label']);
    }

    public function testTheHeadersSayWhatIsAForecastAndWhichMethodIsCheaper(): void
    {
        self::assertSame(['Actual costs', 'cheaper'], $this->screen->methodHeader(ExpenseMethod::Actual, true));
        self::assertSame(['Actual costs', ''], $this->screen->methodHeader(ExpenseMethod::Actual, false));
        self::assertSame(['At year end', 'Forecast'], $this->screen->yearEndHeader(true));
        self::assertSame(['At year end', ''], $this->screen->yearEndHeader(false));
    }

    /**
     * Every row of a summary, to date and at the year end ten times as much, the figures with steps.
     *
     * @return list<SummaryRow>
     */
    private function rows(): array
    {
        $czk = Currency::from('CZK');
        $amounts = ['income' => '10000', 'costs' => '3000', 'social' => '1000', 'health' => '700', 'sickness' => '100', 'income_tax' => '1300', 'levies' => '3100', 'child_bonus' => '500', 'take_home' => '4400'];
        $kinds = ['social' => 'detail', 'health' => 'detail', 'sickness' => 'detail', 'income_tax' => 'detail', 'levies' => 'subtotal', 'take_home' => 'total'];
        $rows = [];
        foreach ($amounts as $key => $amount) {
            $rows[] = new SummaryRow($key, ucfirst($key), $kinds[$key] ?? null, new TaxFigure(Money::of($amount, $czk), '/steps/'.$key), new TaxFigure(Money::of($amount.'0', $czk), '/steps/'.$key.'?part=year_end'));
        }

        return $rows;
    }

    /**
     * @param list<SummaryRow> $rows
     * @param list<string>     $keys
     *
     * @return list<SummaryRow>
     */
    private function only(array $rows, array $keys): array
    {
        return array_values(array_filter($rows, static fn (SummaryRow $row): bool => \in_array($row->key, $keys, true)));
    }

    /**
     * @return array{string, string}
     */
    private function minors(SummaryRow $row): array
    {
        return [(string) $row->toDate?->amount->minor(), (string) $row->yearEnd?->amount->minor()];
    }
}

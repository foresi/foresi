<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Margin\Integration\Ui\Screen;

use Foresi\Margin\Application\CostSources;
use Foresi\Margin\Application\KnownGap;
use Foresi\Margin\Application\MarginCellItem;
use Foresi\Margin\Application\MarginCellView;
use Foresi\Margin\Application\MarginFigures;
use Foresi\Margin\Application\MarginRowView;
use Foresi\Margin\Application\MarginTableView;
use Foresi\Margin\Contract\CostDocument;
use Foresi\Margin\Infrastructure\Column\MarginLine;
use Foresi\Margin\Integration\Ui\Screen\MarginScreen;
use Foresi\Shared\Application\Format\MoneyText;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Margin\Support\FixedCostSource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the screen makes of the known gaps of a table: the note, a link for a document it can name and the
 * plain id for one it cannot.
 */
final class MarginScreenTest extends KernelTestCase
{
    public function testTheNoteCountsTheDocumentsAndLinksTheOnesItCanName(): void
    {
        $source = new FixedCostSource();
        $source->documents['d1'] = new CostDocument('d1', null, new \DateTimeImmutable('2026-11-03'), [], false, 'USD-0042', '/received-documents/documents/d1');

        $page = $this->screen($source)->table($this->table([new KnownGap('missing_exchange_rate', ['d1', 'gone'])]));

        self::assertNotNull($page['gaps']);
        self::assertSame('The cost of 2 documents is not counted, their exchange rate is missing.', $page['gaps']['text']);
        self::assertSame([['label' => 'USD-0042', 'href' => '/received-documents/documents/d1'], ['label' => 'gone', 'href' => null]], $page['gaps']['documents']);
    }

    public function testADocumentIdThatIsNoUuidGetsNoAssignLinkInsteadOfAnError(): void
    {
        $none = MarginFigures::none();
        $item = new MarginCellItem('not-a-uuid', 'Cloud Host', null, Money::ofMinor(100, Currency::of('CZK')), 'unassigned', null, null);

        $page = $this->screen(new FixedCostSource())->cell(new MarginCellView('unassigned', null, '2026-11', $none, [], [$item]));

        self::assertNull($page['costs']['items'][0]['assign']);
    }

    public function testNoGapsNoNote(): void
    {
        self::assertNull($this->screen(new FixedCostSource())->table($this->table([]))['gaps']);
    }

    public function testTheTotalsAddEachRowOnceAndOnlyTheLinesShown(): void
    {
        $screen = $this->screen(new FixedCostSource());
        $lines = $screen->lines($this->clients());

        self::assertSame(['client:a.revenue', 'client:a.costs', 'client:a.margin', 'client:b.revenue', 'client:b.costs', 'client:b.margin', 'own.costs', 'unassigned.costs'], $this->ids($lines));
        self::assertSame([[], []], [$screen->withTotals([], true), $screen->withTotals([], false)]);

        $all = $screen->withTotals($lines, true);
        self::assertSame(['total.revenue', 'total.costs', 'total.margin'], $this->ids(\array_slice($all, 8)));
        self::assertSame([[[30_000, 5_000], 35_000], [[10_300, 1_000], 11_300], [[19_700, 4_000], 23_700]], array_map($this->minor(...), \array_slice($all, 8)));
        self::assertSame(['All clients and costs', 'total'], [$all[8]->label, $all[8]->kind]);

        // The margins of the clients alone: the costs of no client have no margin line.
        $margins = $screen->withTotals([$lines[2], $lines[5]], false);
        self::assertSame(['client:a.margin', 'client:b.margin', 'total.margin'], $this->ids($margins));
        self::assertSame([[28_000, 4_000], 32_000], $this->minor($margins[2]));
        self::assertSame('All rows shown', $margins[2]->label);
        // Two lines of one client, in their order.
        $one = $screen->withTotals([$lines[3], $lines[5]], false);
        self::assertSame(['total.revenue', 'total.margin'], $this->ids(\array_slice($one, 2)));
        self::assertSame([[[10_000, 5_000], 15_000], [[8_000, 4_000], 12_000]], array_map($this->minor(...), \array_slice($one, 2)));
    }

    public function testNoLineIsShownWhenNoRowHasAFigure(): void
    {
        self::assertSame([], $this->screen(new FixedCostSource())->lines(new MarginTableView('2026-11', '2026-11', ['2026-11'], [new MarginRowView('own', 'own', null, null, [], MarginFigures::none()), new MarginRowView('unassigned', 'unassigned', null, null, [], MarginFigures::none())], [], MarginFigures::none(), [], 0)));
    }

    public function testARowOfTheTableAndItsFigures(): void
    {
        $screen = $this->screen(new FixedCostSource());
        [$revenue, $costs, $margin, , , , $own, $unassigned] = $lines = $screen->lines($this->clients());
        $total = $screen->withTotals($lines, true)[9];

        self::assertSame(['id' => 'client:a.revenue', 'kind' => 'detail', 'group' => ['key' => 'client:a', 'label' => 'Client A']], $screen->row($revenue, 2));
        self::assertSame('subtotal', $screen->row($margin, 2)['kind']);
        self::assertArrayNotHasKey('badge', $screen->row($own, 2)['group']);
        self::assertSame(['key' => 'unassigned', 'label' => 'Unassigned', 'badge' => ['label' => '2 documents']], $screen->row($unassigned, 2)['group']);
        self::assertSame(['key' => 'unassigned', 'label' => 'Unassigned', 'badge' => ['label' => '1 document']], $screen->row($unassigned, 1)['group']);
        self::assertArrayNotHasKey('badge', $screen->row($unassigned, 0)['group']);

        $none = $screen->totalFigure($own)['none'];
        self::assertSame(['figure' => '200.00', 'none' => $none, 'href' => '/margin/cell?row=client:a&month=2026-11', 'label' => 'Client A, Nov 2026, Revenue: 200.00'], $screen->figure($revenue, 0));
        self::assertSame(['figure' => '', 'none' => $none], $screen->figure($revenue, 1));
        // A cost paid and not rebilled is behind the costs, also where the client bears no other.
        self::assertSame(['figure' => '', 'none' => $none, 'badge' => ['label' => 'Not rebilled 1'], 'href' => '/margin/cell?row=client:a&month=2026-11', 'label' => 'Client A, Nov 2026, Costs: '.$none], $screen->figure($costs, 0));
        // The margin and the totals open nothing.
        self::assertSame(['figure' => '200.00', 'none' => $none], $screen->figure($margin, 0));
        self::assertSame(['figure' => '103.00', 'none' => $none], $screen->figure($total, 0));
        self::assertSame(['figure' => '113.00', 'none' => $none], $screen->totalFigure($total));
        self::assertSame(['figure' => '', 'none' => $none], $screen->totalFigure($costs));
    }

    /**
     * Client A earns 200 in November with a cost not rebilled, client B 100 and 50 of which 20 and 10
     * are its costs, 80 is of the firm's own use and 3 nobody claimed, in November.
     */
    private function clients(): MarginTableView
    {
        $figures = static fn (int $revenue, int $costs, int $unrebilled = 0): MarginFigures => new MarginFigures(Money::ofMinor($revenue, Currency::of('CZK')), Money::ofMinor($costs, Currency::of('CZK')), $unrebilled);
        $rows = [
            new MarginRowView('client:a', 'client', 'a', 'Client A', ['2026-11' => $figures(20_000, 0, 1)], $figures(20_000, 0, 1)),
            new MarginRowView('client:b', 'client', 'b', 'Client B', ['2026-11' => $figures(10_000, 2_000), '2026-12' => $figures(5_000, 1_000)], $figures(15_000, 3_000)),
            new MarginRowView('own', 'own', null, null, ['2026-11' => $figures(0, 8_000)], $figures(0, 8_000)),
            new MarginRowView('unassigned', 'unassigned', null, null, ['2026-11' => $figures(0, 300)], $figures(0, 300)),
        ];

        return new MarginTableView('2026-11', '2026-12', ['2026-11', '2026-12'], $rows, [], MarginFigures::none(), [], 2);
    }

    /**
     * @param list<MarginLine> $lines
     *
     * @return list<string>
     */
    private function ids(array $lines): array
    {
        return array_map(static fn (MarginLine $line): string => $line->id(), $lines);
    }

    /**
     * @return array{list<int>, int}
     */
    private function minor(MarginLine $line): array
    {
        return [array_map(static fn (MarginFigures $figures): int => $line->amount($figures)->minor(), $line->figures), $line->amount($line->total)->minor()];
    }

    /**
     * @param list<KnownGap> $gaps
     */
    private function table(array $gaps): MarginTableView
    {
        $none = MarginFigures::none();
        $own = new MarginRowView('own', 'own', null, null, ['2026-11' => $none], $none);
        $unassigned = new MarginRowView('unassigned', 'unassigned', null, null, ['2026-11' => $none], $none);

        return new MarginTableView('2026-11', '2026-11', ['2026-11'], [$own, $unassigned], ['2026-11' => $none], $none, $gaps, 0);
    }

    private function screen(FixedCostSource $source): MarginScreen
    {
        self::bootKernel();
        $container = self::getContainer();
        $locales = $container->get(LocaleSwitcher::class);
        $locales->setLocale('en');

        return new MarginScreen($container->get(MoneyText::class), new CostSources([$source]), $locales, $container->get(TranslatorInterface::class), $container->get(UrlGeneratorInterface::class));
    }
}

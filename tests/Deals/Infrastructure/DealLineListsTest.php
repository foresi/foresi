<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Infrastructure;

use Foresi\Deals\Application\View\DealLineLists;
use Foresi\Tests\Deals\Support\SalesScreenTestCase;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The lines of a deal are a list with views (docs/design/list-pages.md, rule 10): one list for
 * every deal, whose page its links and forms keep.
 */
final class DealLineListsTest extends SalesScreenTestCase
{
    use ListPageAssertions;

    public function testTheLinesAreAListWithViews(): void
    {
        self::assertListWithViews(self::getContainer()->get(DealLineLists::class), 'deals.lines', ['name', 'billing', 'project'], ['all' => false]);
    }

    public function testTheLinesHaveTheirToolbarSearchAndBuilder(): void
    {
        $deal = $this->newDeal('Roof audit');
        foreach (['Travel' => '50', 'Inspection' => '900'] as $name => $price) {
            $form = $this->client->request('GET', '/deals/'.$deal->id().'/lines/new')->filter('#deal-line-form')->form();
            $form['name'] = $name;
            $form['unitPrice'] = $price;
            $currency = $form['currency'];
            self::assertInstanceOf(ChoiceFormField::class, $currency);
            $currency->select('EUR');
            $this->client->submit($form);
        }
        $path = '/deals/'.$deal->id();

        $crawler = $this->client->request('GET', $path);
        self::assertListTable($crawler, '[data-deal-lines]', ['widths' => '']);
        self::assertSame(['Travel', 'Inspection'], $this->names($crawler));
        // The project column is offered only while a line has a project.
        self::assertCount(0, $crawler->filter('[data-deal-lines] th:contains("Project")'));
        self::assertSame('/deals/'.$deal->id(), $crawler->filter('[data-deal-lines] form[role="search"]')->attr('action'));

        self::assertSame(['Inspection'], $this->names($this->client->request('GET', $path.'?q=insp')));
        self::assertSame(['Travel'], $this->names(self::applyBuilder($this->client, $path, 'name', 'Trav')));
        // The totals stay those of the whole deal.
        self::assertStringContainsString("950.00\u{a0}€", $this->client->getCrawler()->filter('[data-deal-lines] tfoot')->text());
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('[data-deal-lines] tbody tr')->each(static fn (Crawler $row): string => trim($row->filter('a[data-row-link]')->first()->text()));
    }
}

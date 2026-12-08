<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Meetings\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Meetings\Application\View\MeetingTrashLists;
use Foresi\Meetings\Application\View\SeriesLists;
use Foresi\Meetings\Domain\Meeting;
use Foresi\Meetings\Domain\MeetingSeries;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The series and the trash of Meetings are lists with views (docs/design/list-pages.md, rule 8):
 * their toolbar, widths a person drags, the builder's Apply, the search, and the series' Archived
 * tab as a view, which its old address leads to.
 */
final class MeetingListsTest extends WebTestCase
{
    use ListPageAssertions;

    private KernelBrowser $client;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    public function testTheSeriesAreAListWithViews(): void
    {
        self::assertListWithViews(self::getContainer()->get(SeriesLists::class), 'meetings.series', ['name', 'visibility', 'meetings', 'last', 'archived'], ['all' => false, 'archived' => false]);
        $this->signIn();
        $this->series('Production weekly');
        $old = $this->series('Old board');
        $crawler = $this->client->request('GET', '/meetings/series');
        $this->client->submit($crawler->filter('form[action="/meetings/series/'.$old.'/archive"]')->form());

        $crawler = $this->client->request('GET', '/meetings/series');
        self::assertResponseIsSuccessful();
        self::assertListTable($crawler, '[data-series-page]', ['widths' => '']);
        self::assertSame(['Production weekly'], $this->names($crawler));
        self::assertSame(['Old board'], $this->names($this->client->request('GET', '/meetings/series?view=archived')));

        // The Archived tab's address before the views.
        $this->client->request('GET', '/meetings/series?archived=1');
        self::assertResponseRedirects('/meetings/series?view=archived', 301);

        self::assertSame(['Production weekly'], $this->names(self::applyBuilder($this->client, '/meetings/series', 'name', 'Prod')));
        self::assertSame([], $this->names($this->client->request('GET', '/meetings/series?q=Nothing')));
        self::assertSelectorTextContains('[data-series-page]', 'Nothing matches the filter');
    }

    public function testTheTrashIsAListWithViews(): void
    {
        self::assertListWithViews(self::getContainer()->get(MeetingTrashLists::class), 'meetings.trash', ['title', 'held_on', 'deleted_at'], ['all' => false]);
        $this->signIn();
        foreach (['Kick-off', 'Retrospective'] as $title) {
            $crawler = $this->client->request('GET', '/meetings/new');
            $values = $crawler->filter('#meeting-form')->form()->getPhpValues();
            $this->client->request('POST', '/meetings/new', ['title' => $title, 'heldOn' => '2026-11-30'] + $values);
            $id = $this->em()->getRepository(Meeting::class)->findOneBy(['title' => $title])?->id();
            self::assertIsString($id);
            $crawler = $this->client->request('GET', '/meetings/'.$id);
            $this->client->submit($crawler->filter('form[action="/meetings/'.$id.'/trash"]')->form());
        }

        $crawler = $this->client->request('GET', '/meetings/trash');
        self::assertResponseIsSuccessful();
        self::assertListTable($crawler, '[data-meetings-trash-page]', ['widths' => '']);
        self::assertSame(['Kick-off', 'Retrospective'], $this->sorted($this->names($crawler)));

        $crawler = self::applyBuilder($this->client, '/meetings/trash', 'title', 'Kick');
        self::assertSame(['Kick-off'], $this->names($crawler));
        self::assertSame([], $this->names($this->client->request('GET', '/meetings/trash?q=Nothing')));

        // A row's restore takes the meeting out of the trash.
        $crawler = $this->client->request('GET', '/meetings/trash');
        $this->client->submit($crawler->filter('[data-meetings-trash-page] tbody tr[data-id] form')->first()->form());
        self::assertCount(1, $this->names($this->client->request('GET', '/meetings/trash')));
    }

    private function series(string $name): string
    {
        $crawler = $this->client->request('GET', '/meetings/series/new');
        $values = $crawler->filter('#series-form')->form()->getPhpValues();
        $this->client->request('POST', '/meetings/series/new', ['name' => $name] + $values);
        self::assertResponseRedirects('/meetings/series');
        $id = $this->em()->getRepository(MeetingSeries::class)->findOneBy(['name' => $name])?->id();
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $page): array
    {
        // The first cell without the line a phone shows under it.
        return $page->filter('main tbody tr[data-id]')->each(static function (Crawler $row): string {
            $cell = $row->filter('th, td')->first();
            $secondary = $cell->filter('[data-row-secondary]');

            return trim(0 === $secondary->count() ? $cell->text() : substr($cell->text(), 0, -\strlen($secondary->text())));
        });
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    private function em(): EntityManagerInterface
    {
        $em = $this->browser->em();
        $em->clear();

        return $em;
    }

    private function signIn(): void
    {
        $this->browser->seed();
        // A firm, so the instance is past its first-run setup.
        $em = $this->browser->em();
        $em->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        $em->flush();
        $this->browser->signIn();
    }
}

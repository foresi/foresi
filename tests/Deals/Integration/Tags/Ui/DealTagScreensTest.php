<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Tags\Ui;

use Foresi\Deals\Application\Api\TrashDealInput;
use Foresi\Deals\Application\Api\UpdateDealInput;
use Foresi\Deals\Application\DealWrites;
use Foresi\Deals\Application\View\DealLists;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Contract\Tags;
use Foresi\Tests\Deals\Support\SalesScreenTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The tags of deals on the screens (spec 36.18): the deal's page shows them in its
 * side column with the picker of the Tags module, which brings the person back to the
 * deal; a deal in the trash shows them without it; the list shows them in a column
 * and filters by them; and the deal's history tells the tags added and removed.
 */
final class DealTagScreensTest extends SalesScreenTestCase
{
    public function testTheDealsPageShowsItsTagsAndThePicker(): void
    {
        $deal = $this->newDeal('Roof audit')->id();
        $vip = $this->tag('VIP');
        $this->tag('Retainer');
        $this->tagDeal($deal, addTags: ['VIP']);

        $crawler = $this->client->request('GET', '/deals/'.$deal);

        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('[data-deal-details] [data-deal-tags] [data-record-tags]');
        self::assertCount(1, $panel);
        self::assertSame(['VIP'], $panel->filter('ul li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        $form = $panel->filter('form[action="/tags/deal/'.$deal.'"]');
        self::assertCount(1, $form, 'the picker posts to the Tags module');
        self::assertSame('/deals/'.$deal, $form->filter('input[name="return"]')->attr('value'));

        // Ticking another tag and keeping the first comes back to the deal with both.
        $this->client->request('POST', '/tags/deal/'.$deal, [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'tags' => [$vip, $this->tagId('Retainer')],
            'return' => '/deals/'.$deal,
        ]);
        self::assertResponseRedirects('/deals/'.$deal, 303);
        $crawler = $this->client->request('GET', '/deals/'.$deal);
        self::assertSame(['Retainer', 'VIP'], $crawler->filter('[data-deal-tags] ul li')->each(static fn (Crawler $tag): string => trim($tag->text())));
    }

    public function testADealInTheTrashShowsItsTagsWithoutThePicker(): void
    {
        $deal = $this->newDeal('Roof audit')->id();
        $this->tagDeal($deal, addTags: ['VIP']);
        $this->actAsOwner();
        self::getContainer()->get(DealWrites::class)->trash(new TrashDealInput($deal));

        $crawler = $this->client->request('GET', '/deals/'.$deal);

        self::assertResponseIsSuccessful();
        self::assertSame(['VIP'], $crawler->filter('[data-deal-tags] ul li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        self::assertCount(0, $crawler->filter('[data-deal-tags] form'));
        $this->client->request('GET', '/tags/deal/'.$deal);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheListShowsTheTagsAndFiltersByThem(): void
    {
        $roof = $this->newDeal('Roof audit')->id();
        $this->newDeal('Chimney check');
        $this->tagDeal($roof, addTags: ['VIP']);
        $vip = $this->tagId('VIP');

        $crawler = $this->client->request('GET', '/deals');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-deal-stage] tbody tr')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Roof audit'));
        self::assertStringContainsString('VIP', $row->text());

        $filter = rawurlencode(WorkingFilter::encode(ViewFilter::all(new Condition(DealLists::TAGS, 'is_any_of', [$vip]))));
        $crawler = $this->client->request('GET', '/deals?f='.$filter);
        self::assertResponseIsSuccessful();
        self::assertSame(['Roof audit'], $crawler->filter('[data-deal-stage] tbody tr')->each(static fn (Crawler $row): string => trim($row->filter('a')->first()->text())));
        // The filter sheet names the tag the condition holds, and picks tags with the Tags module's picker.
        self::assertStringContainsString('VIP', $crawler->filter('main')->text());
        self::assertStringContainsString($this->router(Tags::PICK_ROUTE), (string) $this->client->getResponse()->getContent());
    }

    public function testTheHistoryTellsTheTagsAddedAndRemoved(): void
    {
        // Each change a minute after the one before, so that each is a step of its own.
        $clock = new MockClock('2026-11-23 10:00:00', 'UTC');
        Clock::set($clock);
        try {
            $deal = $this->newDeal('Roof audit')->id();
            $clock->modify('+1 minute');
            $this->tagDeal($deal, addTags: ['VIP', 'Retainer']);
            $clock->modify('+1 minute');
            $this->tagDeal($deal, removeTags: ['VIP']);
        } finally {
            Clock::set(new NativeClock());
        }

        $crawler = $this->client->request('GET', '/deals/'.$deal.'/history');

        self::assertResponseIsSuccessful();
        self::assertSame([
            'Example Company: Tag removed: VIP',
            'Example Company: Tags added: VIP, Retainer',
            'Example Company: Created the deal',
        ], $crawler->filter('[data-deal-history] li > span')->each(static fn (Crawler $text): string => trim($text->text())));
    }

    /**
     * @param list<string> $addTags
     * @param list<string> $removeTags
     */
    private function tagDeal(string $deal, array $addTags = [], array $removeTags = []): void
    {
        $this->actAsOwner();
        self::getContainer()->get(DealWrites::class)->update(new UpdateDealInput($deal, addTags: $addTags, removeTags: $removeTags));
        $this->em()->clear();
    }

    private function tag(string $name): string
    {
        $this->actAsOwner();
        $id = self::getContainer()->get(TagWrites::class)->create(new CreateTagInput($name))->id();
        $this->em()->clear();

        return $id;
    }

    private function tagId(string $name): string
    {
        $this->actAsOwner();
        $ids = self::getContainer()->get(Tags::class)->matching([$name]);
        self::assertCount(1, $ids);

        return $ids[0];
    }

    private function router(string $route): string
    {
        return self::getContainer()->get('router')->generate($route);
    }
}

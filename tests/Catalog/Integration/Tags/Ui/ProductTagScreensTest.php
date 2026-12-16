<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Catalog\Integration\Tags\Ui;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The tags of a product on its screens (spec 36.18): picked on its page, told in its
 * history, and a column and a filter of the list.
 */
final class ProductTagScreensTest extends WebTestCase
{
    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-15 10:00:00', 'UTC');
        Clock::set($this->clock);
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testTheTagsArePickedOnTheProductAndToldInItsHistory(): void
    {
        $id = $this->product();
        $vip = $this->tag('VIP', TagColour::Purple);

        $crawler = $this->client->request('GET', '/catalog/products/'.$id);
        $picker = $crawler->filter('[data-record-tags] form');
        self::assertSame('/tags/product/'.$id, $picker->attr('action'));
        self::assertSame('/catalog/products/'.$id, $picker->filter('input[name="return"]')->attr('value'));

        $this->clock->modify('+1 minute');
        $this->client->request('POST', '/tags/product/'.$id, ['_token' => $picker->filter('input[name="_token"]')->attr('value'), 'tags' => [$vip->id()], 'create' => 'Seasonal', 'return' => '/catalog/products/'.$id]);
        self::assertResponseRedirects('/catalog/products/'.$id, 303);
        $crawler = $this->client->followRedirect();

        self::assertSame(['Seasonal', 'VIP'], $crawler->filter('[data-record-tags] ul li')->each(static fn (Crawler $badge): string => trim($badge->text())));
        self::assertSame(['Example Company: Tags added: VIP, Seasonal', 'Example Company: Created the product'], $crawler->filter('[data-product-history] li > span')->each(static fn (Crawler $text): string => trim($text->text())));
    }

    public function testTheListShowsTheTagsAndFiltersByThem(): void
    {
        $id = $this->product();
        $vip = $this->tag('VIP', TagColour::Purple);
        $token = $this->client->request('GET', '/catalog/products/'.$id)->filter('[data-record-tags] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/tags/product/'.$id, ['_token' => $token, 'tags' => [$vip->id()]]);

        $crawler = $this->client->request('GET', '/catalog/products');
        self::assertResponseIsSuccessful();
        self::assertContains('tags', $crawler->filter('colgroup col[data-column]')->each(static fn (Crawler $col): string => (string) $col->attr('data-column')));
        self::assertStringContainsString('VIP', $crawler->filter('tbody tr[data-id="'.$id.'"]')->text());

        $this->client->request('GET', '/tags/pick', ['q' => 'v']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"label":"VIP"', (string) $this->client->getResponse()->getContent());
    }

    private function product(): string
    {
        $this->browser->seed();
        $this->browser->signIn();
        $this->client->submit($this->client->request('GET', '/catalog/products/new')->filter('#product-form')->form(['name' => 'Roof audit', 'unit' => 'piece', 'billingKind' => 'one_off']));
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM catalog_product');
        self::assertIsString($id);

        return $id;
    }

    private function tag(string $name, TagColour $colour): Tag
    {
        $tag = new Tag($name, $colour, new \DateTimeImmutable(), null);
        $this->em->persist($tag);
        $this->em->flush();

        return $tag;
    }
}

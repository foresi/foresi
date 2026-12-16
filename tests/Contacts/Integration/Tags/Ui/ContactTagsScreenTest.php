<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\Tags\Ui;

use Foresi\Contacts\Infrastructure\View\AddressBookLists;
use Foresi\Party\Application\View\ContactLists;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Tests\Contacts\Integration\Tags\ContactTagsTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The tags of contacts on the address book's screens (spec 36.18): a column of badges
 * and a field of the filter in the list, the tags and their picker on the contact's
 * page, and the tags added and taken away in its history.
 */
final class ContactTagsScreenTest extends ContactTagsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->browser->signIn();
    }

    public function testTheListShowsTheTagsAndFiltersByThem(): void
    {
        $alpha = $this->contact('Alpha Example');
        $this->contact('Beta Example');
        $vip = $this->tag('VIP', 'pink');
        $this->tagContact($alpha, [$vip, $this->tag('Partner')]);

        [$tagged, $plain] = $this->rows('/contacts?cols=name,tags&sort=name');
        self::assertStringEndsWith('Partner VIP', $tagged, 'the tags as badges, by name');
        self::assertStringStartsWith('Alpha Example', $tagged);
        self::assertStringStartsWith('Beta Example', $plain);
        self::assertStringNotContainsString('VIP', $plain);
        self::assertSame(['Partner', 'VIP'], $this->client->getCrawler()->filter('table tbody tr')->first()->filter('td span.rounded-sm')->each(static fn (Crawler $badge): string => trim($badge->text())));

        $field = self::getContainer()->get(ContactLists::class)->list()->fields[AddressBookLists::TAGS] ?? null;
        self::assertNotNull($field);
        self::assertSame([FieldType::Reference, AddressBookLists::SOURCE_TAG], [$field->type, $field->source]);
        $filter = static fn (Condition $condition): string => '/contacts?cols=name&sort=name&f='.WorkingFilter::encode(ViewFilter::all($condition));
        self::assertSame(['Alpha Example'], $this->names($filter(new Condition(AddressBookLists::TAGS, 'is_any_of', [$vip]))));
        self::assertStringContainsString('/tags/pick', (string) $this->client->getResponse()->getContent(), 'the filter picks the tags with the picker of the Tags module');
        self::assertSame(['Beta Example'], $this->names($filter(new Condition(AddressBookLists::TAGS, 'is_empty'))));
    }

    public function testTheContactsPageShowsItsTagsAndThePicker(): void
    {
        $alpha = $this->contact('Alpha Example');
        $this->tagContact($alpha, [$this->tag('VIP')]);

        $crawler = $this->client->request('GET', '/contacts/'.$alpha);

        self::assertResponseIsSuccessful();
        $tags = $crawler->filter('[data-record-tags]');
        self::assertCount(1, $tags);
        self::assertSame(['VIP'], $tags->filter('ul li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        self::assertSame('/tags/contact/'.$alpha, $tags->filter('form[data-multi-select]')->attr('action'));
        self::assertSame('/contacts/'.$alpha, $tags->filter('form[data-multi-select] input[name="return"]')->attr('value'));

        // The tags show on every tab of the contact.
        self::assertCount(1, $this->client->request('GET', '/contacts/'.$alpha.'?tab=history')->filter('[data-record-tags]'));
    }

    public function testThePickerChangesTheTagsAndTheHistoryTellsThem(): void
    {
        $alpha = $this->contact('Alpha Example');
        $vip = $this->tag('VIP');
        $page = '/contacts/'.$alpha;
        $form = $this->client->request('GET', $page)->filter('[data-record-tags] form[data-multi-select]');
        $token = (string) $form->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/tags/contact/'.$alpha, ['_token' => $token, 'tags' => [$vip], 'create' => 'Partner', 'return' => $page]);
        self::assertResponseRedirects($page, 303);
        self::assertSame(['Partner', 'VIP'], array_column($this->tags()->on($alpha), 'name'), 'a ticked tag and a new one');
        $partner = $this->tags()->on($alpha)[0]['id'];
        $this->client->request('POST', '/tags/contact/'.$alpha, ['_token' => $token, 'tags' => [$partner], 'return' => $page]);
        self::assertResponseRedirects($page, 303);

        $crawler = $this->client->request('GET', '/contacts/'.$alpha.'?tab=history');

        self::assertResponseIsSuccessful();
        $entries = $crawler->filter('[data-party-history] li')->each(static fn (Crawler $li): string => trim((string) preg_replace('/\s+/', ' ', $li->text())));
        self::assertCount(1, array_filter($entries, static fn (string $entry): bool => str_contains($entry, 'Tags added: Partner, VIP')), implode("\n", $entries));
        self::assertCount(1, array_filter($entries, static fn (string $entry): bool => str_contains($entry, 'Tag removed: VIP')), implode("\n", $entries));
        self::assertSame([], array_filter($entries, static fn (string $entry): bool => str_contains($entry, 'tags_link') || str_contains($entry, 'recordId')), 'A tag is told by its name, not as a row.');
    }

    /**
     * @return list<string> the name of each row of the list at the address
     */
    private function names(string $url): array
    {
        return array_map(static fn (string $row): string => 1 === preg_match('/^\w+ Example/', $row, $name) ? $name[0] : $row, $this->rows($url));
    }

    /**
     * @return list<string> the text of each row of the list at the address
     */
    private function rows(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler->filter('table tbody tr')->each(static fn (Crawler $row): string => trim((string) preg_replace('/\s+/', ' ', $row->text())));
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Meetings\Integration\Contacts\Ui;

use Foresi\Contacts\Contract\ContactTabs;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Integration\Contacts\Ui\MeetingsContactTab;
use Foresi\Tests\Meetings\Support\RecordMeetings;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Meetings tab of a contact: after the activities, before the documents,
 * its body the meetings linked to the contact that the person sees.
 */
final class MeetingsContactTabTest extends ApiTestCase
{
    use RecordMeetings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRecordMeetings();
    }

    public function testTheContactShowsAMeetingsTabWithItsMeetings(): void
    {
        $meeting = $this->meeting('Kick-off', '2026-11-27', 'contact', $this->customerId);
        [, $colleague, $secret] = $this->colleague();
        $this->meeting('Salary talk', '2026-11-28', 'contact', $this->customerId, $secret, [$colleague]);
        $this->meeting('Other', '2026-11-28', 'project', $this->id($this->call('foresi_create_project', ['name' => 'Roof audit'])));
        $this->signIn();

        $crawler = $this->client->request('GET', '/contacts/'.$this->customerId);
        self::assertResponseIsSuccessful();
        $tabs = $crawler->filter('main nav[aria-label="Contact sections"] a')->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]);
        self::assertContains(['Meetings', '/contacts/'.$this->customerId.'?tab=meetings'], $tabs);
        $names = array_column($tabs, 0);
        $position = array_search('Meetings', $names, true);
        // After the activities (weight 105) and the deals (100), before the documents (110).
        foreach (['Activities' => true, 'Deals' => true, 'Documents' => false] as $other => $before) {
            $at = array_search($other, $names, true);
            if (false !== $at) {
                self::assertSame($before, $at < $position, $other);
            }
        }

        $crawler = $this->client->request('GET', '/contacts/'.$this->customerId.'?tab=meetings');
        self::assertResponseIsSuccessful();
        self::assertSame('/meetings/for/contact/'.$this->customerId, $crawler->filter('turbo-frame#'.ContactTabs::FRAME)->attr('src'));

        $crawler = $this->client->request('GET', '/meetings/for/contact/'.$this->customerId, server: ['HTTP_TURBO_FRAME' => ContactTabs::FRAME]);
        self::assertResponseIsSuccessful();
        self::assertSame([$meeting], $crawler->filter('turbo-frame#'.ContactTabs::FRAME.' [data-record-meeting]')->each(static fn (Crawler $item): string => (string) $item->attr('data-record-meeting')));
        self::assertSame('/meetings/new?link_kind=contact&link_id='.$this->customerId, $crawler->filter('a[data-record-meeting-new]')->attr('href'));

        // The meeting names the contact.
        $crawler = $this->client->request('GET', '/meetings/'.$meeting);
        self::assertSelectorTextContains('[data-meeting-link]', 'Contact:');
        self::assertCount(1, $crawler->filter('[data-meeting-link]'));
    }

    public function testTheNewMeetingFormOpensWithTheContactLinked(): void
    {
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/new', ['link_kind' => 'contact', 'link_id' => $this->customerId]);

        self::assertResponseIsSuccessful();
        self::assertSame('contact:'.$this->customerId, $crawler->filter('[data-meeting-links] input[name="links[]"]')->attr('value'));
    }

    public function testTheTabIsOfferedToTheStaffOnly(): void
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $tab = new MeetingsContactTab(self::getContainer()->get(UrlGeneratorInterface::class), $translator, self::getContainer()->get(\Foresi\Identity\Contract\StaffCheck::class));
        $context = ['contactId' => $this->customerId];
        $label = $translator->trans('meetings.meetings.title');
        self::assertNotSame('meetings.meetings.title', $label);

        $tokens->setToken(null);
        self::getContainer()->get(MeetingVisibility::class)->forget();
        self::assertSame([], [...$tab->items(ContactTabs::SLOT, $context)]);
        [$guest] = $this->colleague(Role::Guest);
        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($guest->id(), $guest->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(MeetingVisibility::class)->forget();
        self::assertSame([], [...$tab->items(ContactTabs::SLOT, $context)]);
        $this->signIn($guest);
        $this->client->request('GET', '/meetings/for/contact/'.$this->customerId);
        self::assertResponseStatusCodeSame(403);

        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($this->user->id(), $this->user->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(MeetingVisibility::class)->forget();
        $items = [...$tab->items(ContactTabs::SLOT, $context)];
        self::assertCount(1, $items);
        self::assertSame(['key' => 'meetings', 'label' => $label, 'href' => '/meetings/for/contact/'.$this->customerId], $items[0]->data);
        self::assertSame(107, $items[0]->weight);
        self::assertSame([], [...$tab->items('other.slot', $context)]);
        self::assertSame([], [...$tab->items(ContactTabs::SLOT, [])]);
        self::assertSame([], [...$tab->items(ContactTabs::SLOT, ['contactId' => 5])]);
    }
}

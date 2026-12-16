<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Meetings\Ui;

use Foresi\Deals\Contract\SalesSlots;
use Foresi\Deals\Domain\Stage;
use Foresi\Deals\Integration\Meetings\DealMeetingTarget;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Meetings\Application\MeetingTargets;
use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Integration\Deals\Ui\DealMeetingsSection;
use Foresi\Tests\Meetings\Support\RecordMeetings;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A deal as the record of a meeting: the meetings linked to it show in the
 * Meetings section of its page, the deal is named on the meeting, and a deal
 * in the trash counts as gone.
 */
final class DealMeetingsTest extends ApiTestCase
{
    use RecordMeetings;

    private string $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRecordMeetings(ApiScope::from('deals:write'));
        $this->em()->persist(new Stage('inquiry', null, 0, new \DateTimeImmutable('2026-11-01 10:00:00')));
        $this->em()->flush();
        $this->deal = $this->id($this->call('foresi_create_deal', ['title' => 'Roof audit', 'client_party_id' => $this->customerId, 'idempotency_key' => 'create-roof-audit']));
    }

    public function testAMeetingAboutADealShowsInItsMeetingsSection(): void
    {
        $meeting = $this->meeting('Kick-off', '2026-11-27', 'deal', $this->deal);
        $past = $this->meeting('Briefing', '2026-11-10', 'deal', $this->deal);
        $this->signIn();
        $page = '/deals/'.$this->deal;

        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        $tabs = $crawler->filter('[data-deal-tabs] nav a')->each(static fn (Crawler $tab): string => (string) $tab->attr('href'));
        $position = array_search($page.'?tab=meetings', $tabs, true);
        self::assertIsInt($position);
        // After the activities (weight 10), before the documents (20).
        foreach ([$page => true, $page.'?tab=documents' => false] as $other => $before) {
            $at = array_search($other, $tabs, true);
            if (false !== $at) {
                self::assertSame($before, $at < $position, $other);
            }
        }

        $crawler = $this->client->request('GET', $page.'?tab=meetings');
        self::assertResponseIsSuccessful();
        self::assertSame(['Meetings'], $crawler->filter('[data-deal-tabs] nav a[aria-current="page"]')->each(static fn (Crawler $tab): string => trim($tab->text())));
        self::assertSame(['meetings'], $crawler->filter('[data-deal-section]')->each(static fn (Crawler $section): string => (string) $section->attr('data-deal-section')));
        $frame = $crawler->filter('[data-deal-section="meetings"] turbo-frame#deal-section-meetings');
        self::assertSame('/meetings/for/deal/'.$this->deal, $frame->attr('src'));

        $crawler = $this->client->request('GET', $frame->attr('src'), server: ['HTTP_TURBO_FRAME' => 'deal-section-meetings']);
        self::assertResponseIsSuccessful();
        self::assertSame([$meeting], $crawler->filter('[data-record-meetings-upcoming] [data-record-meeting]')->each(static fn (Crawler $item): string => (string) $item->attr('data-record-meeting')));
        self::assertSame([$past], $crawler->filter('[data-record-meetings-past] [data-record-meeting]')->each(static fn (Crawler $item): string => (string) $item->attr('data-record-meeting')));
        self::assertSame('/meetings/new?link_kind=deal&link_id='.$this->deal, $crawler->filter('a[data-record-meeting-new]')->attr('href'));

        // The meeting names the deal, linking to it.
        $crawler = $this->client->request('GET', '/meetings/'.$meeting);
        self::assertResponseIsSuccessful();
        self::assertSame('Deal: Roof audit', trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-meeting-link]')->text())));
        self::assertSame($page, $crawler->filter('[data-meeting-link] a')->attr('href'));
    }

    public function testADealInTheTrashShowsNothingAndIsNotFound(): void
    {
        $meeting = $this->meeting('Kick-off', '2026-11-27', 'deal', $this->deal);
        $this->call('foresi_trash_deal', ['deal_id' => $this->deal, 'idempotency_key' => 'trash-roof-audit']);
        $this->signIn();

        $this->client->request('GET', '/meetings/for/deal/'.$this->deal, server: ['HTTP_TURBO_FRAME' => 'deal-section-meetings']);
        self::assertResponseStatusCodeSame(404);
        $crawler = $this->client->request('GET', '/meetings/'.$meeting);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-meeting-link]'));
        self::assertStringNotContainsString('Roof audit', (string) $this->client->getResponse()->getContent());
        $crawler = $this->client->request('GET', '/meetings/new', ['link_kind' => 'deal', 'link_id' => $this->deal]);
        self::assertCount(0, $crawler->filter('input[name="links[]"]'));
    }

    public function testTheNewMeetingFormOpensWithTheDealLinked(): void
    {
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/new', ['link_kind' => 'deal', 'link_id' => $this->deal]);

        self::assertResponseIsSuccessful();
        $links = $crawler->filter('[data-meeting-links] input[name="links[]"]');
        self::assertCount(1, $links);
        self::assertSame('deal:'.$this->deal, $links->attr('value'));
        self::assertNotNull($links->attr('checked'));
        self::assertStringContainsString('Deal: Roof audit', $crawler->filter('[data-meeting-links]')->text());
        self::assertContains('deal', self::getContainer()->get(MeetingTargets::class)->kinds());
    }

    public function testAGuestGetsNoSectionAndNoFragment(): void
    {
        [$guest] = $this->colleague(Role::Guest);
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $section = $this->section();
        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($guest->id(), $guest->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(MeetingVisibility::class)->forget();

        self::assertSame([], [...$section->items(SalesSlots::DEAL_SECTIONS, ['dealId' => $this->deal])]);
        $this->signIn($guest);
        $this->client->request('GET', '/meetings/for/deal/'.$this->deal);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheSectionIsOfferedToTheStaffAfterTheActivities(): void
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $section = $this->section();
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $label = $translator->trans('meetings.meetings.title');
        self::assertNotSame('meetings.meetings.title', $label);

        $tokens->setToken(null);
        self::getContainer()->get(MeetingVisibility::class)->forget();
        self::assertSame([], [...$section->items(SalesSlots::DEAL_SECTIONS, ['dealId' => $this->deal])]);
        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($this->user->id(), $this->user->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(MeetingVisibility::class)->forget();

        $items = [...$section->items(SalesSlots::DEAL_SECTIONS, ['dealId' => $this->deal])];
        self::assertCount(1, $items);
        self::assertSame(['key' => 'meetings', 'label' => $label, 'href' => '/meetings/for/deal/'.$this->deal], $items[0]->data);
        self::assertSame(15, $items[0]->weight);
        self::assertSame([], [...$section->items('other.slot', ['dealId' => $this->deal])]);
        self::assertSame([], [...$section->items(SalesSlots::DEAL_SECTIONS, [])]);
        self::assertSame([], [...$section->items(SalesSlots::DEAL_SECTIONS, ['dealId' => 5])]);
    }

    public function testTheTargetAnswersOnlyForDeals(): void
    {
        $target = self::getContainer()->get(DealMeetingTarget::class);
        $this->signIn();
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($this->user->id(), $this->user->email(), 'hash'), 'main', ['ROLE_USER']));

        self::assertSame(['deal'], $target->kinds());
        self::assertTrue($target->canSee('deal', $this->deal));
        self::assertTrue($target->canLink('deal', $this->deal));
        self::assertSame('Roof audit', $target->label('deal', $this->deal));
        self::assertSame('/deals/'.$this->deal, $target->url('deal', $this->deal));

        $missing = '0198c0de-0000-7000-8000-000000000000';
        foreach ([['project', $this->deal], ['deal', 'not-an-id'], ['deal', ''], ['deal', $missing]] as [$kind, $id]) {
            self::assertFalse($target->canSee($kind, $id), $kind.' '.$id);
            self::assertFalse($target->canLink($kind, $id), $kind.' '.$id);
            self::assertNull($target->label($kind, $id), $kind.' '.$id);
            self::assertNull($target->url($kind, $id), $kind.' '.$id);
        }

        // A deal in the trash counts as gone.
        $this->call('foresi_trash_deal', ['deal_id' => $this->deal, 'idempotency_key' => 'trash-roof-audit']);
        self::assertFalse($target->canSee('deal', $this->deal));
        self::assertNull($target->label('deal', $this->deal));
        self::assertNull($target->url('deal', $this->deal));
    }

    private function section(): DealMeetingsSection
    {
        return new DealMeetingsSection(self::getContainer()->get(UrlGeneratorInterface::class), self::getContainer()->get(TranslatorInterface::class), self::getContainer()->get(\Foresi\Identity\Contract\StaffCheck::class));
    }
}

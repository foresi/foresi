<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Meetings\Infrastructure;

use Foresi\Identity\Domain\Role;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Meetings\Application\MeetingTargets;
use Foresi\Meetings\Application\MeetingVisibility;
use Foresi\Meetings\Infrastructure\Slot\ProjectMeetingsSection;
use Foresi\Tests\Meetings\Support\RecordMeetings;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Foresi\Work\Contract\ProjectSlots;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The meetings about a record: a project's Meetings tab lists the meetings
 * linked to it that the person sees, the upcoming ones first, and "New
 * meeting" opens the form with the project linked.
 */
final class RecordMeetingsTest extends ApiTestCase
{
    use RecordMeetings;

    private string $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRecordMeetings();
        $this->project = $this->id($this->call('foresi_create_project', ['name' => 'Roof audit']));
    }

    public function testAMeetingAboutAProjectShowsOnItsMeetingsTab(): void
    {
        $this->meeting('Kick-off', '2026-11-27', 'project', $this->project);
        $this->signIn();
        $page = '/projects/'.$this->project;

        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        $tabs = $crawler->filter('[data-project-tabs] a')->each(static fn (Crawler $tab): string => (string) $tab->attr('href'));
        $meetings = array_search($page.'?tab=meetings', $tabs, true);
        self::assertIsInt($meetings);
        // After the activities (weight 10) and the tabs of the lower weights, before the budget (20).
        foreach ([$page.'?tab=activities' => true, $page.'?tab=budget' => false] as $other => $before) {
            $position = array_search($other, $tabs, true);
            if (false !== $position) {
                self::assertSame($before, $position < $meetings, $other);
            }
        }
        self::assertCount(0, $crawler->filter('[data-project-section]'), 'the list stays the tab shown by default');

        $crawler = $this->client->request('GET', $page.'?tab=meetings');
        self::assertResponseIsSuccessful();
        self::assertSame(['Meetings'], $crawler->filter('[data-project-tabs] a[aria-current="page"]')->each(static fn (Crawler $tab): string => trim($tab->text())));
        $frame = $crawler->filter('[data-project-section="meetings"] turbo-frame#project-section-meetings');
        self::assertCount(1, $frame);
        self::assertSame('/meetings/for/project/'.$this->project, $frame->attr('src'));
    }

    public function testTheFragmentListsTheUpcomingAndThePastMeetingsTheSoonestAndTheLatestFirst(): void
    {
        // Today, Thursday 26 November, still counts as upcoming; yesterday as past.
        $later = $this->meeting('Review', '2026-12-03', 'project', $this->project);
        $today = $this->meeting('Kick-off', '2026-11-26', 'project', $this->project);
        $yesterday = $this->meeting('Site visit', '2026-11-25', 'project', $this->project);
        $earlier = $this->meeting('Briefing', '2026-11-10', 'project', $this->project);
        $this->meeting('Another project', '2026-11-27', 'contact', $this->customerId);
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#project-section-meetings'));
        self::assertCount(0, $crawler->filter('nav, header'), 'a frame, not a page');
        self::assertSame([$today, $later], $crawler->filter('[data-record-meetings-upcoming] li[data-record-meeting]')->each(static fn (Crawler $item): string => (string) $item->attr('data-record-meeting')));
        self::assertSame([$yesterday, $earlier], $crawler->filter('[data-record-meetings-past] li[data-record-meeting]')->each(static fn (Crawler $item): string => (string) $item->attr('data-record-meeting')));
        self::assertSame(['Kick-off', 'Review', 'Site visit', 'Briefing'], $crawler->filter('a[data-record-meeting-title]')->each(static fn (Crawler $title): string => trim($title->text())));
        self::assertSame('/meetings/'.$today, $crawler->filter('[data-record-meeting="'.$today.'"] a[data-record-meeting-title]')->attr('href'));
        self::assertStringContainsString('2026-11-26', $crawler->filter('[data-record-meeting="'.$today.'"] [data-record-meeting-when]')->text());
        self::assertStringContainsString('(4)', $crawler->filter('[data-record-meetings] h2')->text());
        self::assertSame('/meetings/new?link_kind=project&link_id='.$this->project, $crawler->filter('a[data-record-meeting-new]')->attr('href'));
        self::assertNotNull($crawler->filter('a[data-record-meeting-new]')->attr('data-dialog'));

        $this->client->request('GET', '/meetings/for/project/'.$this->project);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav', 'without a frame it is a page');
    }

    public function testAProjectWithoutMeetingsSaysSo(): void
    {
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-record-meetings-upcoming], [data-record-meetings-past], [data-record-meeting]'));
        self::assertStringContainsString('(0)', $crawler->filter('[data-record-meetings] h2')->text());
        self::assertCount(1, $crawler->filter('a[data-record-meeting-new]'));

        $this->meeting('Kick-off', '2026-11-27', 'project', $this->project);
        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);
        self::assertCount(1, $crawler->filter('[data-record-meetings-upcoming]'));
        self::assertCount(0, $crawler->filter('[data-record-meetings-past]'));
    }

    public function testOnlyThePastMeetingsHaveNoUpcomingGroup(): void
    {
        $this->meeting('Briefing', '2026-11-10', 'project', $this->project);
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);

        self::assertCount(0, $crawler->filter('[data-record-meetings-upcoming]'));
        self::assertCount(1, $crawler->filter('[data-record-meetings-past] [data-record-meeting]'));
    }

    public function testAMeetingThePersonDoesNotSeeIsNotListed(): void
    {
        [, $colleague, $secret] = $this->colleague();
        $mine = $this->meeting('Kick-off', '2026-11-27', 'project', $this->project);
        // A one-off meeting of the colleague, who is its only attendee.
        $this->meeting('Salary talk', '2026-11-28', 'project', $this->project, $secret, [$colleague]);
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);

        self::assertSame([$mine], $crawler->filter('[data-record-meeting]')->each(static fn (Crawler $item): string => (string) $item->attr('data-record-meeting')));
        self::assertStringNotContainsString('Salary talk', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('(1)', $crawler->filter('[data-record-meetings] h2')->text());
    }

    public function testAnArchivedProjectListsItsMeetingsButTakesNoNewOne(): void
    {
        $this->meeting('Kick-off', '2026-11-27', 'project', $this->project);
        $this->call('foresi_archive_project', ['project_id' => $this->project]);
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-record-meeting]'));
        self::assertCount(0, $crawler->filter('[data-record-meeting-new]'));
    }

    public function testAGuestIsRefusedTheFragment(): void
    {
        $this->meeting('Kick-off', '2026-11-27', 'project', $this->project);
        [$guest] = $this->colleague(Role::Guest);
        $this->signIn($guest);

        $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownKindOrRecordIsNotFound(): void
    {
        $this->signIn();
        $missing = '0198c0de-0000-7000-8000-000000000000';

        foreach (['/meetings/for/nothing/'.$this->project, '/meetings/for/project/'.$missing, '/meetings/for/contact/'.$missing, '/meetings/for/project/not-an-id'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    public function testTheNewMeetingFormOpensWithTheRecordLinked(): void
    {
        $this->signIn();

        $crawler = $this->client->request('GET', '/meetings/new', ['link_kind' => 'project', 'link_id' => $this->project]);

        self::assertResponseIsSuccessful();
        $links = $crawler->filter('[data-meeting-links] input[name="links[]"]');
        self::assertCount(1, $links);
        self::assertSame('project:'.$this->project, $links->attr('value'));
        self::assertNotNull($links->attr('checked'));
        self::assertStringContainsString('Project: Roof audit', $crawler->filter('[data-meeting-links]')->text());

        // Saved, the meeting is about the project.
        $form = $crawler->filter('#meeting-form')->form();
        $form['title'] = 'Kick-off';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/meetings/for/project/'.$this->project, server: ['HTTP_TURBO_FRAME' => 'project-section-meetings']);
        self::assertSame(['Kick-off'], $crawler->filter('a[data-record-meeting-title]')->each(static fn (Crawler $title): string => trim($title->text())));
    }

    public function testABogusOrUnlinkableLinkIsIgnored(): void
    {
        $this->call('foresi_archive_project', ['project_id' => $this->id($this->call('foresi_create_project', ['name' => 'Old roof']))]);
        $archived = $this->id($this->call('foresi_create_project', ['name' => 'Old shed']));
        $this->call('foresi_archive_project', ['project_id' => $archived]);
        $this->signIn();

        foreach ([
            ['link_kind' => 'project', 'link_id' => '0198c0de-0000-7000-8000-000000000000'],
            ['link_kind' => 'nothing', 'link_id' => $this->project],
            ['link_kind' => 'project', 'link_id' => 'not-an-id'],
            ['link_kind' => 'project', 'link_id' => $archived],
            ['link_kind' => 'project'],
            [],
        ] as $query) {
            $crawler = $this->client->request('GET', '/meetings/new', $query);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('input[name="links[]"]'), json_encode($query, \JSON_THROW_ON_ERROR));
        }
    }

    public function testTheTabIsOfferedToTheStaffOnly(): void
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $section = new ProjectMeetingsSection(self::getContainer()->get(UrlGeneratorInterface::class), $translator, self::getContainer()->get(\Foresi\Identity\Contract\StaffCheck::class));
        $label = $translator->trans('meetings.meetings.title');
        self::assertNotSame('meetings.meetings.title', $label);
        $context = ['projectId' => $this->project];
        $href = '/meetings/for/project/'.$this->project;

        // Nobody signed in, and a guest, get no tab.
        $tokens->setToken(null);
        self::getContainer()->get(MeetingVisibility::class)->forget();
        self::assertSame([], [...$section->items(ProjectSlots::SECTIONS, $context)]);
        [$guest] = $this->colleague(Role::Guest);
        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($guest->id(), $guest->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(MeetingVisibility::class)->forget();
        self::assertSame([], [...$section->items(ProjectSlots::SECTIONS, $context)]);

        $tokens->setToken(new UsernamePasswordToken(new SecurityUser($this->user->id(), $this->user->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(MeetingVisibility::class)->forget();
        $items = [...$section->items(ProjectSlots::SECTIONS, $context)];
        self::assertCount(1, $items);
        self::assertSame(['key' => 'meetings', 'label' => $label, 'href' => $href], $items[0]->data);
        self::assertSame(15, $items[0]->weight);
        // Another slot, or a context without a project, is not its business.
        self::assertSame([], [...$section->items('other.slot', $context)]);
        self::assertSame([], [...$section->items(ProjectSlots::SECTIONS, [])]);
        self::assertSame([], [...$section->items(ProjectSlots::SECTIONS, ['projectId' => 5])]);
    }

    public function testTheRecordKindsFollowTheInstalledModules(): void
    {
        $kinds = self::getContainer()->get(MeetingTargets::class)->kinds();
        $deals = \in_array(\Foresi\Deals\DealsBundle::class, self::getContainer()->getParameter('kernel.bundles'), true);

        self::assertContains('project', $kinds);
        self::assertContains('contact', $kinds);
        self::assertSame($deals, \in_array('deal', $kinds, true));
        self::assertCount($deals ? 3 : 2, $kinds);

        $this->signIn();
        if (!$deals) {
            $this->client->request('GET', '/meetings/for/deal/0198c0de-0000-7000-8000-000000000000');
            self::assertResponseStatusCodeSame(404);
            $this->client->request('GET', '/meetings/new', ['link_kind' => 'deal', 'link_id' => '0198c0de-0000-7000-8000-000000000000']);
            self::assertCount(0, $this->client->getCrawler()->filter('input[name="links[]"]'));
        }
    }
}

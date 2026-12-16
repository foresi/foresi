<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Tags\Ui;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\WorkShare;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The tags of projects on the screens (spec 36.18): a column of badges and a field of
 * the filter on the index, the tags with their picker among the facts of a project's
 * page, read-only to a guest it is shared with, also on their list of what is shared
 * with them, and each change in the project's history.
 */
final class ProjectTagsScreensTest extends WebTestCase
{
    private const string GUEST = 'guest@example.com';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        $this->browser->seed();
        $this->browser->signIn();
    }

    public function testTheIndexShowsTheTagsAsBadgesAndFiltersByThem(): void
    {
        $website = $this->project('Website');
        $this->project('Office move');
        $design = $this->tagged($website, 'Design');

        $crawler = $this->client->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/tags/pick', (string) $this->client->getResponse()->getContent(), 'the filter picks the tags with the picker of the Tags module');
        self::assertContains('Tags', $crawler->filter('thead th')->each(static fn (Crawler $th): string => trim($th->text())));
        self::assertSame(['Design'], $this->row($crawler, 'Website')->filter('[data-badges] > *')->each(static fn (Crawler $badge): string => trim($badge->text())));
        self::assertCount(0, $this->row($crawler, 'Office move')->filter('[data-badges]'));

        $shown = fn (string $op, mixed $value): array => $this->names($this->client->request('GET', '/projects?'.http_build_query([WorkingFilter::PARAM => WorkingFilter::encode(ViewFilter::all(new Condition('tags', $op, $value)))])));
        self::assertSame(['Website'], $shown('is_any_of', [$design]));
        self::assertSame(['Office move'], $shown('is_not', $design));
        self::assertSame(['Office move'], $shown('is_empty', null));
        $crawler = $this->client->request('GET', '/projects?'.http_build_query([WorkingFilter::PARAM => WorkingFilter::encode(ViewFilter::all(new Condition('tags', 'is_any_of', [$design])))]));
        self::assertStringContainsString('Tags: Design', $crawler->filter('main')->text(), 'the condition names the tag');
    }

    public function testTheProjectsPageShowsItsTagsWithThePickerWhichChangesThemInTheHistory(): void
    {
        $website = $this->project('Website');
        $this->tagged($website, 'Design');
        $retainer = $this->tag('Retainer');

        $crawler = $this->client->request('GET', '/projects/'.$website);
        self::assertResponseIsSuccessful();
        $tags = $crawler->filter('[data-project-facts] [data-project-tags] [data-record-tags]');
        self::assertCount(1, $tags);
        self::assertSame(['Design'], $tags->filter('ul li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        self::assertCount(1, $tags->filter('[action="/tags/project/'.$website.'"]'), 'the picker posts to the Tags module');
        self::assertCount(1, $this->client->request('GET', '/projects/'.$website.'/board')->filter('[data-project-facts] [data-record-tags]'), 'the board shows them too');

        $this->client->request('POST', '/tags/project/'.$website, [
            '_token' => $this->token($tags),
            'tags' => [$retainer],
            'return' => '/projects/'.$website,
        ]);
        self::assertResponseRedirects('/projects/'.$website);
        self::assertSame(['Retainer'], array_map(static fn ($tag): string => $tag->name, self::getContainer()->get(Tags::class)->of('project', [$website])[$website] ?? []));

        $history = $this->client->request('GET', '/projects/'.$website.'/history')->filter('[data-project-history] li > span')->each(static fn (Crawler $text): string => trim($text->text()));
        self::assertSame('Example Company: Tag added: Retainer; Tag removed: Design', $history[0], 'the tags by name');
    }

    public function testAGuestSeesTheTagsOfAProjectSharedWithThemButChangesNone(): void
    {
        $website = $this->project('Website');
        $plain = $this->project('Office move');
        $this->tagged($website, 'Design');
        $guest = $this->guest();
        foreach ([$website, $plain] as $id) {
            $this->em->persist(WorkShare::of($this->em->find(Project::class, $id) ?? throw new \LogicException('Project.'), $guest, new \DateTimeImmutable()));
        }
        $this->em->flush();
        $this->client->getCookieJar()->clear();
        $this->client->submit($this->client->request('GET', '/login')->filter('form button[type="submit"]')->form(['_username' => self::GUEST, '_password' => IdentityFixtures::PASSWORD]));

        $crawler = $this->client->request('GET', '/projects/'.$website);
        self::assertResponseIsSuccessful();
        $tags = $crawler->filter('[data-record-tags]');
        self::assertSame(['Design'], $tags->filter('ul li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        self::assertCount(0, $tags->filter('[action]'), 'no picker');
        self::assertCount(0, $this->client->request('GET', '/projects/'.$plain)->filter('[data-record-tags]'), 'nothing of a project with no tags');
        $this->client->request('GET', '/tags/project/'.$website);
        self::assertResponseStatusCodeSame(404, 'a guest may not change the tags of a project');

        $crawler = $this->client->request('GET', '/shared');
        self::assertResponseIsSuccessful();
        self::assertContains('Tags', $crawler->filter('thead th')->each(static fn (Crawler $th): string => trim($th->text())));
        self::assertSame(['Design'], $this->row($crawler, 'Website')->filter('[data-badges] > *')->each(static fn (Crawler $badge): string => trim($badge->text())));
    }

    private function project(string $name): string
    {
        $this->client->submit($this->client->request('GET', '/projects/new')->filter('#project-form')->form(['name' => $name]));
        self::assertResponseStatusCodeSame(303);
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM project WHERE name = ?', [$name]);
        self::assertIsString($id);

        return $id;
    }

    private function tag(string $name): string
    {
        $tag = new Tag($name, TagColour::Green, new \DateTimeImmutable(), null);
        $this->em->persist($tag);
        $this->em->flush();

        return $tag->id();
    }

    /**
     * A tag on the project, linked as a seed: its history does not tell it.
     */
    private function tagged(string $projectId, string $name): string
    {
        $id = $this->tag($name);
        $this->em->persist(new TagLink($this->em->find(Tag::class, $id) ?? throw new \LogicException('Tag.'), 'project', $projectId, new \DateTimeImmutable(), null));
        $this->em->flush();

        return $id;
    }

    private function guest(): Membership
    {
        $user = $this->browser->fixtures->user(self::GUEST);
        $this->browser->fixtures->join($user, Role::Guest);

        return $this->em->getRepository(Membership::class)->findOneBy(['user' => $user->id()]) ?? throw new \LogicException('Membership.');
    }

    private function token(Crawler $tags): string
    {
        $token = $tags->filter('input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function row(Crawler $crawler, string $name): Crawler
    {
        return $crawler->filter('tbody tr')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $name));
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('tbody tr td:first-child [data-row-link]')->each(static fn (Crawler $cell): string => trim($cell->text()));
    }
}

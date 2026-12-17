<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Integration\Ui\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Role;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagView;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Tags\Fixtures\FixtureTagTarget;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The tags of one record of another module, ticked in a dialog the record's page opens,
 * and the tags a list's filter picks from (spec 36.18).
 */
final class RecordTagControllerTest extends WebTestCase
{
    private const string NOTE = '0193a000-0000-7000-8000-00000000000a';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
    }

    public function testTheTagsOfARecordAreTickedAndANewOneIsCreated(): void
    {
        $this->signIn();
        $urgent = $this->tag('Urgent', TagColour::Red);
        $this->tag('Design', TagColour::Green);

        $crawler = $this->client->request('GET', '/tags/fixture_note/'.self::NOTE, ['return' => '/fixture-notes/'.self::NOTE.'?tab=details']);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Tags of Note '.self::NOTE.' ·', trim($crawler->filter('title')->text()));
        self::assertSame(['Design', 'Urgent'], $crawler->filter('#record-tags-form fieldset label')->each(static fn (Crawler $label): string => trim($label->text())));
        self::assertCount(1, $crawler->filter('#record-tags-create'));

        $form = $crawler->filter('#record-tags-form')->form();
        $values = $form->getPhpValues();
        $values['tags'] = [$urgent->id()];
        $values['create'] = 'Key client';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/fixture-notes/'.self::NOTE.'?tab=details', 303);
        self::assertSame(['Key client', 'Urgent'], $this->namesOn(self::NOTE));
    }

    public function testWithoutAPageToComeBackToTheRecordsOwnPageIsShown(): void
    {
        $this->signIn();
        $urgent = $this->tag('Urgent', TagColour::Red);

        foreach (['https://example.com/elsewhere', '//example.com/elsewhere', 'relative', ''] as $return) {
            $this->post(['tags' => [$urgent->id()], 'return' => $return]);
            self::assertResponseRedirects('/fixture-notes/'.self::NOTE, 303, $return);
        }
    }

    public function testARefusedChangeIsToldAndChangesNothing(): void
    {
        $this->signIn();
        $this->tag('Urgent', TagColour::Red);

        $this->post(['create' => str_repeat('x', 61), 'return' => '/fixture-notes/'.self::NOTE]);

        self::assertResponseRedirects('/fixture-notes/'.self::NOTE, 303);
        self::assertSame([], $this->namesOn(self::NOTE));
        $this->client->request('GET', '/settings/tags');
        self::assertSelectorTextContains('main', 'The name is at most 60 characters long.');
    }

    public function testATokenIsNeededToSave(): void
    {
        $this->signIn();
        $urgent = $this->tag('Urgent', TagColour::Red);

        $this->client->request('POST', '/tags/fixture_note/'.self::NOTE, ['_token' => 'forged', 'tags' => [$urgent->id()]]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->namesOn(self::NOTE));
    }

    public function testARecordTheModuleDoesNotLetBeTaggedIsNotFound(): void
    {
        $this->signIn();
        $target = self::getContainer()->get(FixtureTagTarget::class); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only)
        self::assertInstanceOf(FixtureTagTarget::class, $target);
        $target->locked = [self::NOTE];

        foreach (['/tags/fixture_note/'.self::NOTE, '/tags/no_such_kind/'.self::NOTE, '/tags/fixture_note/not-an-id'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    public function testAGuestTicksButCreatesNoTag(): void
    {
        $this->signIn(Role::Guest);
        $urgent = $this->tag('Urgent', TagColour::Red);

        $crawler = $this->client->request('GET', '/tags/fixture_note/'.self::NOTE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#record-tags-create'));

        // A name of no tag from a guest refuses the whole change.
        $this->post(['tags' => [$urgent->id()], 'create' => 'Mine']);
        self::assertSame([], $this->namesOn(self::NOTE));
        $this->post(['tags' => [$urgent->id()]]);
        self::assertSame(['Urgent'], $this->namesOn(self::NOTE));
    }

    public function testTheFilterPicksTheTagsByAPartOfTheirName(): void
    {
        $this->signIn();
        $this->tag('Urgent', TagColour::Red);
        $this->tag('Design', TagColour::Green);
        $trashed = $this->tag('Old', TagColour::Gray);
        $trashed->trash(null, new \DateTimeImmutable());
        $this->em->flush();

        $this->client->request('GET', '/tags/pick', ['q' => 'GN']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Design'], array_column($this->results(), 'label'));
        $this->client->request('GET', '/tags/pick');
        self::assertSame(['Design', 'Urgent'], array_column($this->results(), 'label'));
        self::assertSame(['id', 'label', 'hint'], array_keys($this->results()[0]));
    }

    public function testAGuestPicksNoTagsForAFilter(): void
    {
        $this->signIn(Role::Guest);

        $this->client->request('GET', '/tags/pick');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function post(array $values): void
    {
        $crawler = $this->client->request('GET', '/tags/fixture_note/'.self::NOTE);
        $token = $crawler->filter('#record-tags-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/tags/fixture_note/'.self::NOTE, ['_token' => $token] + $values);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function results(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['results']);

        $results = [];
        foreach ($data['results'] as $result) {
            self::assertIsArray($result);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function namesOn(string $noteId): array
    {
        $this->em->clear();

        return array_map(static fn (TagView $tag): string => $tag->name, self::getContainer()->get(Tags::class)->of(FixtureTagTarget::KIND, [$noteId])[$noteId] ?? []);
    }

    private function signIn(Role $role = Role::Owner): void
    {
        $this->browser->seed(role: $role);
        $this->browser->signIn();
    }

    private function tag(string $name, TagColour $colour): Tag
    {
        $tag = new Tag($name, $colour, new \DateTimeImmutable(), null);
        $this->em->persist($tag);
        $this->em->flush();

        return $tag;
    }
}

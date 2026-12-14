<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Integration\Ui\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Role;
use Foresi\Tags\Application\View\TagLists;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Tags\Fixtures\FixtureTagTarget;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Settings → Tags: the list with its Trash view, a new tag and a change of one
 * in a dialog, the merge, and the trash whose message undoes it.
 */
final class TagControllerTest extends WebTestCase
{
    use ListPageAssertions;

    private const string NOTE_A = '0193a000-0000-7000-8000-00000000000a';
    private const string NOTE_B = '0193a000-0000-7000-8000-00000000000b';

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

    public function testTheStaffFindTheTagsInTheSettingsAndStartEmpty(): void
    {
        $this->signIn(Role::Member);

        $crawler = $this->client->request('GET', '/settings/tags');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Tags');
        self::assertContains('/settings/tags', $crawler->filter('#sidebar [data-nav-area="settings"] [data-nav-section] li > a')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertSelectorTextContains('main', 'No tags yet');
        self::assertCount(2, $crawler->filter('main a[href="/settings/tags/new"][data-dialog]'));
    }

    public function testTheTagsAreAListWithViewsAndCountTheirRecords(): void
    {
        $this->signIn();
        $design = $this->tag('Design', TagColour::Green);
        $launch = $this->tag('Launch', TagColour::Red);
        $this->carry(self::NOTE_A, $design);
        $this->carry(self::NOTE_B, $design, $launch);
        $this->em->getConnection()->executeStatement('UPDATE tags_tag SET deleted_at = ? WHERE id = ?', ['2026-12-01 10:00:00', $launch->id()]);
        self::assertListWithViews(self::getContainer()->get(TagLists::class), 'tags.tags', ['name', 'records', 'trashed'], ['all' => false, 'trash' => true]);

        $crawler = $this->client->request('GET', '/settings/tags');
        self::assertSame(['Design'], $this->names($crawler));
        self::assertSame(['name', 'preview', 'records'], $this->columns($crawler));
        self::assertSame('Notes 2', trim($crawler->filter('tr[data-id="'.$design->id().'"] td')->eq(2)->text()));
        $this->em->persist(new TagLink($this->em->find(Tag::class, $design->id()) ?? throw new \LogicException('Design.'), 'gone_kind', self::NOTE_A, new \DateTimeImmutable(), null));
        $this->em->flush();
        self::getContainer()->get(Tags::class)->set(FixtureTagTarget::MEMO, self::NOTE_A, [$design->id()]);
        $crawler = $this->client->request('GET', '/settings/tags');
        self::assertSame('Memos 1 · Notes 2 · gone_kind 1', trim($crawler->filter('tr[data-id="'.$design->id().'"] td')->eq(2)->text()), 'A kind no module serves any more shows as it is.');
        self::assertCount(1, $crawler->filter('tbody [data-badges] .bg-badge-green'));
        self::assertListTable($crawler, '[data-tags]', ['widths' => '']);

        $crawler = $this->client->request('GET', '/settings/tags?view=trash');
        self::assertSame(['Launch'], $this->names($crawler));
        self::assertSame(['name', 'records', 'deleted_by', 'deleted_at'], $this->columns($crawler));
        self::assertSelectorTextContains('main [data-trash-purge]', '30 days');
        self::assertSame(['Design'], $this->names($this->client->request('GET', '/settings/tags?q=desi')));
    }

    public function testAGuestIsDenied(): void
    {
        $this->signIn(Role::Guest);

        foreach (['/settings/tags', '/settings/tags/new'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testANewTagNeedsAFreeNameAndTakesTheNextColour(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/settings/tags/new');
        self::assertSame(['', 'blue', 'green', 'purple', 'amber', 'teal', 'pink', 'red', 'gray'], $crawler->filter('#colour option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));

        $crawler = $this->client->submit($crawler->filter('#tag-form')->form(['name' => ' ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter the name of the tag.', trim($crawler->filter('#name-error')->text()));

        $this->client->submit($crawler->filter('#tag-form')->form(['name' => 'Urgent', 'colour' => '']));
        self::assertResponseRedirects('/settings/tags', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The tag Urgent is saved.');
        self::assertSame('blue', $this->em->getConnection()->fetchOne('SELECT colour FROM tags_tag WHERE name = ?', ['Urgent']));

        $crawler = $this->client->request('GET', '/settings/tags/new');
        $crawler = $this->client->submit($crawler->filter('#tag-form')->form(['name' => 'urgent', 'colour' => 'red']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Another tag has this name, whatever its case.', trim($crawler->filter('#name-error')->text()));
    }

    public function testTheDialogFinishesWithTheList(): void
    {
        $this->signIn();
        $header = ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1'];
        $crawler = $this->client->request('GET', '/settings/tags/new', server: $header);
        self::assertCount(1, $crawler->filter('dialog#dialog-page form#tag-form'));

        $this->client->submit($crawler->filter('#tag-form')->form(['name' => 'Design', 'colour' => 'green']), serverParameters: $header);

        self::assertSame(['location' => '/settings/tags'], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testATagIsRenamedAndRecoloured(): void
    {
        $this->signIn();
        $id = $this->tag('Design', TagColour::Green)->id();
        $crawler = $this->client->request('GET', '/settings/tags');
        self::assertSame('/settings/tags/'.$id.'/edit', $crawler->filter('tr[data-id="'.$id.'"] td:first-child a[data-row-link]')->attr('href'));

        $crawler = $this->client->request('GET', '/settings/tags/'.$id.'/edit');
        self::assertSame('Design', $crawler->filter('#name')->attr('value'));
        self::assertSame(['blue', 'green', 'purple', 'amber', 'teal', 'pink', 'red', 'gray'], $crawler->filter('#colour option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        $this->client->submit($crawler->filter('#tag-form')->form(['name' => 'Visual', 'colour' => 'purple']));

        self::assertResponseRedirects('/settings/tags', 303);
        self::assertSame(['name' => 'Visual', 'colour' => 'purple'], $this->em->getConnection()->fetchAssociative('SELECT name, colour FROM tags_tag WHERE id = ?', [$id]));
        $this->client->request('GET', '/settings/tags/01900000-0000-7000-8000-000000000000/edit');
        self::assertResponseStatusCodeSame(404);
    }

    public function testATagIsMergedIntoAnotherAfterSayingWhatChanges(): void
    {
        $this->signIn();
        $client = $this->tag('Client', TagColour::Blue);
        $customer = $this->tag('Customer', TagColour::Green);
        $this->carry(self::NOTE_A, $customer);
        $this->carry(self::NOTE_B, $client, $customer);

        $crawler = $this->client->request('GET', '/settings/tags/'.$customer->id().'/merge');
        self::assertSame(['', $client->id()], $crawler->filter('#target option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertSelectorTextContains('main', '2 records carry Customer');
        $crawler = $this->client->submit($crawler->filter('#tag-merge-form')->form(['target' => '']));
        self::assertResponseStatusCodeSame(422);

        $this->client->submit($crawler->filter('#tag-merge-form')->form(['target' => $client->id()]));

        self::assertResponseRedirects('/settings/tags', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Customer is merged into Client; 2 records changed.');
        self::assertSame(['Client'], $this->em->getConnection()->fetchFirstColumn('SELECT name FROM tags_tag'));
        self::assertCount(2, $this->em->getConnection()->fetchFirstColumn('SELECT id FROM tags_link'));
    }

    public function testTrashingATagIsUndoneFromItsMessageAndRestoredFromTheTrash(): void
    {
        $this->signIn();
        $id = $this->tag('Design', TagColour::Green)->id();
        $crawler = $this->client->request('GET', '/settings/tags');
        $form = $crawler->filter('tr[data-id="'.$id.'"] form[action$="/trash"]')->first();
        self::assertNull($form->attr('data-turbo-confirm'));

        $this->client->submit($form->form());
        self::assertResponseRedirects('/settings/tags', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-tag-trashed]', 'The tag Design is in the trash.');
        self::assertCount(0, $crawler->filter('tr[data-id="'.$id.'"]'));

        $this->client->submit($crawler->filter('[data-tag-trashed] form')->form());
        self::assertResponseRedirects('/settings/tags', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The tag Design is restored on its records.');
        $this->client->submit($crawler->filter('tr[data-id="'.$id.'"] form[action$="/trash"]')->first()->form());

        $crawler = $this->client->request('GET', '/settings/tags?view=trash');
        $this->client->submit($crawler->filter('tr[data-id="'.$id.'"] form[action$="/restore"]')->first()->form());
        self::assertResponseRedirects('/settings/tags?view=trash', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The tag Design is restored on its records.');
        self::assertNull($this->em->getConnection()->fetchOne('SELECT deleted_at FROM tags_tag WHERE id = ?', [$id]));
    }

    public function testARestoreIsRefusedWhileAnotherTagHasTheName(): void
    {
        $this->signIn();
        $id = $this->tag('Design', TagColour::Green)->id();
        $crawler = $this->client->request('GET', '/settings/tags');
        $this->client->submit($crawler->filter('tr[data-id="'.$id.'"] form[action$="/trash"]')->first()->form());
        $this->tag('design', TagColour::Red);

        $crawler = $this->client->request('GET', '/settings/tags?view=trash');
        $this->client->submit($crawler->filter('tr[data-id="'.$id.'"] form[action$="/restore"]')->first()->form());

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Another tag has this name, whatever its case.');
        self::assertCount(1, $crawler->filter('tr[data-id="'.$id.'"]'));
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('[data-tags] tbody tr[data-id]')->each(static fn (Crawler $row): string => trim($row->filter('th, td')->first()->text()));
    }

    /**
     * @return list<string>
     */
    private function columns(Crawler $crawler): array
    {
        return $crawler->filter('[data-tags] colgroup col[data-column]')->each(static fn (Crawler $col): string => (string) $col->attr('data-column'));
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

    private function carry(string $noteId, Tag ...$tags): void
    {
        self::getContainer()->get(Tags::class)->set(FixtureTagTarget::KIND, $noteId, array_values(array_map(static fn (Tag $tag): string => $tag->id(), $tags)));
    }
}

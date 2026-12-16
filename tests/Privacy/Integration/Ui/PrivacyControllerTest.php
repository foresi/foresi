<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Integration\Ui;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Privacy\Fixtures\FixtureAddress;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Fixtures\FixtureSender;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Settings → Privacy, for the owners: the open and closed requests, a new one
 * in a dialog, and a request's page with its findings and the actions in its
 * header.
 */
final class PrivacyControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;
    private Party $jana;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        Clock::set(new MockClock('2026-12-15 10:00:00', 'UTC'));
        $this->jana = new Party(PartyKind::Person, 'Jana Example', null, null, '');
        $this->em->persist($this->jana);
        $this->em->flush();
        new Filesystem()->remove($this->exportsDir());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->exportsDir());
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAnOwnerFindsThePrivacyRequestsInTheSettings(): void
    {
        $this->signIn();

        $crawler = $this->client->request('GET', '/settings/privacy');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Privacy requests');
        self::assertContains('/settings/privacy', $crawler->filter('#sidebar [data-nav-area="settings"] [data-nav-section] li > a')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertSelectorTextContains('main', 'No open requests');
        self::assertCount(2, $crawler->filter('main a[href="/settings/privacy/new"][data-dialog]'));
    }

    /**
     * @return iterable<string, array{Role}>
     */
    public static function staff(): iterable
    {
        yield 'a member' => [Role::Member];
        yield 'a guest' => [Role::Guest];
    }

    #[DataProvider('staff')]
    public function testNobodyButAnOwnerSeesThem(Role $role): void
    {
        $id = $this->recorded()->id();
        $this->signIn($role);

        $crawler = $this->client->request('GET', '/settings/tags');
        self::assertNotContains('/settings/privacy', $crawler->filter('#sidebar a')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        foreach (['/settings/privacy', '/settings/privacy/new', '/settings/privacy/'.$id, '/settings/privacy/'.$id.'/export', '/settings/privacy/'.$id.'/close', '/settings/privacy/'.$id.'/extend', '/settings/privacy/'.$id.'/erasure'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
        $this->client->request('POST', '/settings/privacy/'.$id.'/export');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOwnerRecordsARequestInADialog(): void
    {
        $this->signIn();
        $header = ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1'];

        $crawler = $this->client->request('GET', '/settings/privacy/new', server: $header);
        self::assertCount(1, $crawler->filter('dialog#dialog-page form#privacy-request-form'));
        self::assertSame('2026-12-15', $crawler->filter('#receivedOn')->attr('value'));
        self::assertCount(1, $crawler->filter('#contact'), 'The contact is picked from the address book.');

        $this->client->submit($crawler->filter('#privacy-request-form')->form(['kind' => 'erasure', 'contactId' => '', 'receivedOn' => '2026-12-10']), serverParameters: $header);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-error-summary]', 'Choose the contact the person is, their user, or both.');

        $crawler = $this->client->request('GET', '/settings/privacy/new', server: $header);
        $this->client->submit($crawler->filter('#privacy-request-form')->form(['kind' => 'erasure', 'contactId' => $this->jana->id(), 'receivedOn' => '2026-12-10']), serverParameters: $header);

        $request = $this->em->getRepository(PrivacyRequest::class)->findOneBy([]);
        self::assertInstanceOf(PrivacyRequest::class, $request);
        self::assertSame(['location' => '/settings/privacy/'.$request->id()], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame('2027-01-10', $request->dueOn()->format('Y-m-d'));
    }

    public function testTheListShowsTheOpenAndTheClosedRequests(): void
    {
        $open = $this->recorded('2026-11-01');
        $closed = $this->recorded();
        $closed->close('Answered.', null, new \DateTimeImmutable('2026-12-14 09:00'));
        $this->em->flush();
        $this->signIn();

        $crawler = $this->client->request('GET', '/settings/privacy');
        self::assertSame([$open->id()], $crawler->filter('main tbody tr[data-id]')->each(static fn (Crawler $row): string => (string) $row->attr('data-id')));
        $row = $crawler->filter('tr[data-id="'.$open->id().'"]');
        self::assertStringContainsString('Jana Example', $row->text());
        self::assertStringContainsString('Erasure', $row->text());
        self::assertStringContainsString('2026-12-01', $row->text());
        self::assertCount(1, $row->filter('.bg-badge-red'), 'An overdue request is marked.');

        $crawler = $this->client->request('GET', '/settings/privacy?view=closed');
        self::assertSame([$closed->id()], $crawler->filter('main tbody tr[data-id]')->each(static fn (Crawler $row): string => (string) $row->attr('data-id')));
        self::assertStringContainsString('2026-12-14', $crawler->filter('tr[data-id="'.$closed->id().'"]')->text());
    }

    public function testARequestPageShowsTheFindingsAndHandlesTheExport(): void
    {
        $request = $this->recorded();
        $letter = new FixtureLetter($this->jana->id(), null, 'Dear Jana.', new FixtureSender('Jana Example', new FixtureAddress('1 Example Street', 'CZ')));
        $this->em->persist($letter);
        $this->em->flush();
        $this->signIn();

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Jana Example');
        $found = $crawler->filter('[data-privacy-found] tbody tr')->each(static fn (Crawler $row): string => trim(preg_replace('/\s+/', ' ', $row->text()) ?? ''));
        self::assertSame(['tests letter 1'], array_values(array_filter($found, static fn (string $row): bool => str_starts_with($row, 'tests '))));
        self::assertContains('party contact 1', $found, 'The sources of the installed modules are asked too.');
        self::assertCount(0, $crawler->filter('[data-privacy-download]'));
        self::assertCount(1, $crawler->filter('[data-privacy-extend][data-dialog]'));
        self::assertCount(1, $crawler->filter('[data-privacy-close][data-dialog]'));

        $this->client->submit($crawler->filter('[data-privacy-generate]')->form());
        self::assertResponseRedirects('/settings/privacy/'.$request->id(), 303);
        $crawler = $this->client->followRedirect();
        self::assertSame('generating', $crawler->filter('[data-export-state]')->attr('data-export-state'));
        self::assertNotNull($crawler->filter('[data-privacy-generate] button')->attr('disabled'));
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($request->id(), 'en'));

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertStringContainsString('ready to download until 2026-12-22 10:00', $crawler->filter('[data-privacy-export]')->text());
        $this->client->request('GET', (string) $crawler->filter('[data-privacy-download]')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
    }

    public function testADeadlineIsExtendedAndARequestClosedInDialogs(): void
    {
        $request = $this->recorded();
        $this->signIn();
        $header = ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1'];

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id().'/extend', server: $header);
        self::assertSame(['1', '2'], $crawler->filter('#months option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertStringContainsString('2 months, due on 2027-03-01', $crawler->filter('#months')->text());
        $this->client->submit($crawler->filter('#privacy-extend-form')->form(['months' => '2', 'reason' => '']), serverParameters: $header);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-error-summary]', 'Say why the deadline is extended.');
        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id().'/extend', server: $header);
        $this->client->submit($crawler->filter('#privacy-extend-form')->form(['months' => '2', 'reason' => 'Many records.']), serverParameters: $header);

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertCount(0, $crawler->filter('[data-privacy-extend]'), 'Two months are the most.');
        self::assertStringContainsString('2027-03-01', $crawler->filter('[data-privacy-details]')->text());
        self::assertStringContainsString('Many records.', $crawler->filter('[data-privacy-details]')->text());

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id().'/close', server: $header);
        $this->client->submit($crawler->filter('#privacy-close-form')->form(['note' => 'Erased.']), serverParameters: $header);
        $this->em->clear();
        $closed = $this->em->find(PrivacyRequest::class, $request->id());
        self::assertSame(RequestState::Closed, $closed?->state());
        self::assertSame('Erased.', $closed->closingNote());
        $this->client->request('GET', '/settings/privacy/'.$request->id().'/close');
        self::assertResponseStatusCodeSame(404, 'A closed request is not closed again.');
        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertCount(0, $crawler->filter('[data-privacy-generate]'));
        self::assertSame(ExportState::None, $closed->exportState());
    }

    public function testAnOwnerReadsWhatErasingDoesConfirmsItAndSeesWhatItDid(): void
    {
        $request = $this->recorded();
        $this->signIn();
        $header = ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1'];

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertSame('/settings/privacy/'.$request->id().'/erasure', $crawler->filter('[data-privacy-erase]')->attr('href'));
        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id().'/erasure', server: $header);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('party', $crawler->filter('[data-erasure-counts]')->text());
        $this->client->submit($crawler->filter('#privacy-erasure-form')->form(), serverParameters: $header);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-error-summary]', 'Confirm that the data is erased for good.');
        $this->em->clear();
        self::assertSame('Jana Example', $this->em->find(Party::class, $this->jana->id())?->displayName(), 'Nothing is erased before the owner confirms.');

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id().'/erasure', server: $header);
        $this->client->submit($crawler->filter('#privacy-erasure-form')->form(['confirm' => '1']), serverParameters: $header);
        self::assertSame(json_encode(['location' => '/settings/privacy/'.$request->id()]), $this->client->getResponse()->getContent(), 'The dialog moves to the request.');

        $this->em->clear();
        self::assertSame('[erased]', $this->em->find(Party::class, $this->jana->id())?->displayName());
        self::assertNotNull($this->em->find(PrivacyRequest::class, $request->id())?->erasedAt());
        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertCount(0, $crawler->filter('[data-privacy-erase]'), 'A person is erased once.');
        self::assertStringContainsString('The person\'s data was erased on', $crawler->filter('[data-privacy-erasure-done]')->text());
        $this->client->request('GET', '/settings/privacy/'.$request->id().'/erasure');
        self::assertResponseRedirects('/settings/privacy/'.$request->id());
    }

    public function testAnUnknownRequestIsNotFound(): void
    {
        $this->signIn();

        $this->client->request('GET', '/settings/privacy/0193a000-0000-7000-8000-0000000000ff');

        self::assertResponseStatusCodeSame(404);
    }

    private function signIn(Role $role = Role::Owner): void
    {
        $this->browser->seed(role: $role);
        $this->browser->signIn();
    }

    private function recorded(string $received = '2026-12-01'): PrivacyRequest
    {
        $request = new PrivacyRequest(RequestKind::Erasure, $this->jana->id(), null, new \DateTimeImmutable($received), null, new \DateTimeImmutable('2026-12-15 08:00'));
        $this->em->persist($request);
        $this->em->flush();

        return $request;
    }

    private function exportsDir(): string
    {
        return self::getContainer()->getParameter('app.privacy_exports_dir');
    }
}

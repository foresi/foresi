<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Integration\Ui;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Shared\Infrastructure\Mail\RecordingSystemMailer;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Your data, in the account of anyone signed in: a copy of their data or its
 * erasure asked for in a dialog, the owners told by mail, and the export
 * downloaded once an owner has reviewed and shared it (GDPR Art. 15(4)).
 */
final class AccountPrivacyControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;
    private RecordingSystemMailer $mailer;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        Clock::set(new MockClock('2026-12-15 10:00:00', 'UTC'));
        $this->mailer = new RecordingSystemMailer();
        self::getContainer()->set(SystemMailer::class, $this->mailer);
        new Filesystem()->remove($this->exportsDir());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->exportsDir());
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{Role}>
     */
    public static function people(): iterable
    {
        yield 'a member' => [Role::Member];
        yield 'a guest' => [Role::Guest];
        yield 'an owner' => [Role::Owner];
    }

    #[DataProvider('people')]
    public function testAnyoneSignedInFindsTheirDataInTheAccountMenu(Role $role): void
    {
        $this->signIn($role);

        $crawler = $this->client->request('GET', '/account/privacy');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Your data');
        self::assertCount(1, $crawler->filter('#user-menu a[href="/account/privacy"][data-user-menu-privacy]'));
        self::assertCount(1, $crawler->filter('[data-account-privacy-empty]'));
        self::assertCount(1, $crawler->filter('a[href="/account/privacy/new/access"][data-dialog][data-account-privacy-access]'));
        self::assertCount(1, $crawler->filter('a[href="/account/privacy/new/erasure"][data-dialog][data-account-privacy-erasure]'));
    }

    public function testNobodySignedOutReachesIt(): void
    {
        $this->client->request('GET', '/account/privacy');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAGuestAsksForACopyInADialogAndTheOwnersAreTold(): void
    {
        $this->member('owner@example.com', Role::Owner);
        $this->member('member@example.com', Role::Member);
        $guest = $this->signIn(Role::Guest);
        $header = ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1'];

        $crawler = $this->client->request('GET', '/account/privacy/new/access', server: $header);
        self::assertCount(1, $crawler->filter('dialog#dialog-page form#account-privacy-form'));
        self::assertStringContainsString('An owner of the firm reviews it before it reaches you', $crawler->filter('#account-privacy-form')->text());
        $this->client->submit($crawler->filter('#account-privacy-form')->form(), serverParameters: $header);

        self::assertSame(['location' => '/account/privacy'], json_decode((string) $this->client->getResponse()->getContent(), true));
        $crawler = $this->client->request('GET', '/account/privacy');
        self::assertSelectorTextContains('main', 'The firm has your request for a copy of your data and answers it by 2027-01-15.');
        $card = $crawler->filter('[data-account-privacy-request]');
        self::assertCount(1, $card);
        self::assertSame('open', $card->attr('data-state'));
        self::assertStringContainsString('Waiting for the firm', $card->text());
        self::assertCount(0, $card->filter('[data-account-privacy-download]'));

        $request = $this->em->getRepository(PrivacyRequest::class)->find((string) $card->attr('data-account-privacy-request'));
        self::assertInstanceOf(PrivacyRequest::class, $request);
        self::assertSame(RequestKind::Access, $request->kind());
        self::assertSame($guest->id(), $request->userId());
        self::assertNotNull($request->partyId(), 'A guest asks as the contact they represent too (ADR 0049).');
        self::assertTrue($request->isFiledByPerson());
        self::assertNull($request->handledBy(), 'No owner has handled it yet.');
        self::assertSame('2026-12-15', $request->receivedOn()->format('Y-m-d'));

        self::assertSame(['owner@example.com'], array_map(static fn (SystemMail $mail): string => $mail->to, $this->mailer->sent), 'Only the owners hear of it.');
        $mail = $this->mailer->sent[0];
        self::assertSame('A person asked for access to their data', $mail->subject);
        self::assertStringContainsString('Answer it by 2027-01-15', $mail->text);
        self::assertStringContainsString('/settings/privacy/'.$request->id(), $mail->text);
        self::assertStringNotContainsString('Alex Example', $mail->text, 'The mail names nobody.');
    }

    public function testAPersonAsksForErasureOnceUntilItIsAnswered(): void
    {
        $this->signIn(Role::Member);

        $crawler = $this->client->request('GET', '/account/privacy/new/erasure');
        self::assertStringContainsString('erasure also ends your access', $crawler->filter('#account-privacy-form')->text());
        $this->client->submit($crawler->filter('#account-privacy-form')->form());
        self::assertResponseRedirects('/account/privacy', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The firm has your request for erasure of your data');

        $crawler = $this->client->request('GET', '/account/privacy/new/erasure');
        $this->client->submit($crawler->filter('#account-privacy-form')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#account-privacy-form', 'You have asked for this already.');
        self::assertCount(1, $this->em->getRepository(PrivacyRequest::class)->findAll());

        $this->client->request('GET', '/account/privacy/new/portability');
        self::assertResponseStatusCodeSame(404, 'A person asks for a copy or for erasure.');
    }

    public function testTheOwnerSharesTheReviewedExportAndThePersonDownloadsIt(): void
    {
        $person = $this->member('person@example.com', Role::Member);
        $this->signIn(Role::Owner);
        $request = PrivacyRequest::filedBy(RequestKind::Access, null, $person->id(), new \DateTimeImmutable('2026-12-15 09:00'));
        $this->em->persist($request);
        $request->startExport(new \DateTimeImmutable('2026-12-15 09:30'));
        $this->em->flush();
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($request->id(), 'en'));

        $crawler = $this->client->request('GET', '/settings/privacy/'.$request->id());
        self::assertSelectorTextContains('[data-privacy-details]', 'By the person, from their profile');
        self::assertStringContainsString('Review the export first', $crawler->filter('[data-privacy-export]')->text());
        $this->client->submit($crawler->filter('[data-privacy-share]')->form());
        self::assertResponseRedirects('/settings/privacy/'.$request->id(), 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The person can now download the export from their profile.');
        self::assertStringContainsString('Shared with the person on 2026-12-15 10:00', $crawler->filter('[data-export-shared]')->text());
        self::assertCount(0, $crawler->filter('[data-privacy-share]'), 'Shared once.');

        $this->client->request('GET', '/account/privacy/'.$request->id().'/export');
        self::assertResponseStatusCodeSame(404, 'Nobody else downloads it from their profile, an owner neither.');

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['_username' => 'person@example.com', '_password' => IdentityFixtures::PASSWORD]));
        $crawler = $this->client->request('GET', '/account/privacy');
        $card = $crawler->filter('[data-account-privacy-request="'.$request->id().'"]');
        self::assertSame('shared', $card->attr('data-state'));
        self::assertStringContainsString('You can download it until 2026-12-22 10:00.', $card->text());
        $this->client->request('GET', (string) $card->filter('[data-account-privacy-download]')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
    }

    public function testAnExportNotSharedIsNotDownloaded(): void
    {
        $person = $this->signIn(Role::Member);
        $request = PrivacyRequest::filedBy(RequestKind::Access, null, $person->id(), new \DateTimeImmutable('2026-12-15 09:00'));
        $this->em->persist($request);
        $request->startExport(new \DateTimeImmutable('2026-12-15 09:30'));
        $this->em->flush();
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($request->id(), 'en'));

        $crawler = $this->client->request('GET', '/account/privacy');
        self::assertCount(0, $crawler->filter('[data-account-privacy-download]'));
        $this->client->request('GET', '/account/privacy/'.$request->id().'/export');
        self::assertResponseStatusCodeSame(404);
    }

    private function signIn(Role $role): User
    {
        $user = $this->browser->seed(role: $role);
        $this->browser->signIn();

        return $user;
    }

    private function member(string $email, Role $role): User
    {
        $user = $this->browser->fixtures->user($email);
        $this->browser->fixtures->join($user, $role);

        return $user;
    }

    private function exportsDir(): string
    {
        return self::getContainer()->getParameter('app.privacy_exports_dir');
    }
}

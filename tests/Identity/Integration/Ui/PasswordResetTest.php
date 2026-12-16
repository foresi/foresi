<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Application\SystemMailUnavailable;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Shared\Infrastructure\Mail\RecordingSystemMailer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Forgot password: the sign-in page links to a form that answers every address
 * the same, a link goes only to a member's address and works for an hour and
 * once, and setting the password ends every session and leads back to the
 * sign-in, where the new password works and the old one does not.
 */
final class PasswordResetTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string NEW_PASSWORD = 'a-new-and-long-password';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    /** @var list<SystemMail> */
    private array $mails = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-17 10:00:00');
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $this->browser->seed();
    }

    public function testTheSignInPageLeadsToTheFormThatAsksForTheAddress(): void
    {
        $crawler = $this->client->request('GET', '/login');

        $link = $crawler->filter('#forgot-password');
        self::assertSame('Zapomněli jste heslo?', $link->text());
        self::assertSame('/login/forgot', $link->attr('href'));

        $crawler = $this->client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Obnovení hesla');
        self::assertSame('email', $crawler->filter('#email')->attr('type'));
        self::assertSame('/login', $crawler->filter('#back-to-sign-in')->attr('href'));
    }

    public function testEveryAddressGetsTheSameAnswerAndOnlyAMemberAMail(): void
    {
        $this->browser->em()->persist(new User('former@example.com', 'hash', 'Former Person'));
        $this->browser->em()->flush();

        $answers = [];
        foreach (['nobody@example.com', 'former@example.com', ' TESTING@example.com '] as $email) {
            $this->ask($email);
            self::assertResponseIsSuccessful();
            $answers[] = str_replace(strtolower(trim($email)), '{email}', $this->client->getCrawler()->filter('[data-password-forgot]')->text());
        }

        self::assertSame('sent', $this->client->getCrawler()->filter('[data-password-forgot]')->attr('data-password-forgot'));
        self::assertCount(1, array_unique($answers));
        self::assertStringContainsString('Pokud se adresou {email} přihlašuje nějaký účet, je na ni na cestě odkaz pro nastavení nového hesla. Funguje jednou, 60 minut.', $answers[0]);
        self::assertCount(1, $this->mails);
        $mail = $this->mails[0];
        self::assertSame(IdentityFixtures::EMAIL, $mail->to);
        self::assertSame('Set a new Foresi password', $mail->subject);
        self::assertStringContainsString('Hello Example Company, someone asked to set a new password for your Foresi account testing@example.com.', $mail->text);
        self::assertStringContainsString('The link works once, for 60 minutes.', $mail->text);
        self::assertStringContainsString('If you did not ask for this, ignore this e-mail. Your password stays as it is.', $mail->text);
        self::assertStringContainsString('href="'.$this->linkIn($mail, true).'"', (string) $mail->html);
    }

    public function testTheLinkIsBuiltOnTheInstallationsOwnAddressNotTheRequestsHost(): void
    {
        $crawler = $this->client->request('GET', 'http://attacker.example.com/login/forgot');
        $this->client->submit($crawler->filter('[data-password-forgot] form')->form(['email' => IdentityFixtures::EMAIL]));
        $this->collectMails();

        self::assertCount(1, $this->mails);
        self::assertStringNotContainsString('attacker.example.com', $this->mails[0]->text);
        self::assertStringStartsWith('http://localhost/login/reset/', $this->linkIn($this->mails[0], true));
    }

    public function testTheLinkSetsANewPasswordEndsEverySessionAndLeadsBackToTheSignIn(): void
    {
        $this->browser->signIn();
        self::assertResponseRedirects('/');
        $this->ask(IdentityFixtures::EMAIL);
        $link = $this->linkIn($this->mails[0]);

        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Set a new password');
        self::assertSelectorTextContains('[data-password-reset]', 'Choose a new password for testing@example.com.');
        self::assertSame('new-password', $crawler->filter('#new-password')->attr('autocomplete'));
        self::assertTrue(password_verify(IdentityFixtures::PASSWORD, (string) $this->user()->passwordHash()), 'Opening the link changes nothing.');

        $this->client->submit($crawler->filter('#password-reset-form')->form(['newPassword' => 'short']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#password-reset-form', 'A password has at least 15 characters.');

        $this->client->submit($this->client->getCrawler()->filter('#password-reset-form')->form(['newPassword' => self::NEW_PASSWORD]));
        self::assertResponseRedirects('/login');
        $this->collectMails();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-login-flash]', 'Your password is set. Sign in with it.');
        self::assertSame(IdentityFixtures::EMAIL, $crawler->filter('#username')->attr('value'));
        self::assertCount(2, $this->mails);
        self::assertSame('Your Foresi password was changed', $this->mails[1]->subject);

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', message: 'The session signed in before the reset ended.');

        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Tento odkaz už nefunguje');
        self::assertSelectorExists('[data-password-reset] a[href="/login/forgot"]');

        $this->signIn(IdentityFixtures::PASSWORD);
        self::assertResponseRedirects('/login');
        $this->signIn(self::NEW_PASSWORD);
        self::assertResponseRedirects('/');
    }

    public function testTheLinkStopsWorkingAfterAnHourAndWhenANewerOneIsSent(): void
    {
        $this->ask(IdentityFixtures::EMAIL);
        $first = $this->linkIn($this->mails[0]);
        self::mockTime('+30 minutes');
        $this->ask(IdentityFixtures::EMAIL);
        $second = $this->linkIn($this->mails[1]);

        $this->client->request('GET', $first);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $second);
        self::assertResponseIsSuccessful();

        self::mockTime('+60 minutes');
        $this->client->request('GET', $second);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('[data-password-reset]', 'Už byl použit, nahradil ho novější odkaz, nebo vypršel po 60 minutách.');
    }

    public function testAnAddressGetsThreeLinksAnHourAndTheAnswerStaysTheSame(): void
    {
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $this->ask(IdentityFixtures::EMAIL);
            self::assertResponseIsSuccessful();
            self::assertSame('sent', $this->client->getCrawler()->filter('[data-password-forgot]')->attr('data-password-forgot'));
        }

        self::assertCount(3, $this->mails);
    }

    public function testAClientIsToldToWaitAfterTenRequests(): void
    {
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $this->ask('person'.$attempt.'@example.com');
            self::assertResponseIsSuccessful();
        }
        $this->ask(IdentityFixtures::EMAIL);

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('[data-password-forgot]', 'Z této sítě přišlo příliš mnoho žádostí. Zkuste to znovu za');
        self::assertSame([], $this->mails);
    }

    public function testAnAddressThatIsNoAddressIsAskedAgain(): void
    {
        $this->ask('not-an-address');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-password-forgot]', 'Zadejte e-mailovou adresu, kterou se přihlašujete.');
        self::assertSame('true', $this->client->getCrawler()->filter('#email')->attr('aria-invalid'));
    }

    public function testAForgedFormChangesNothing(): void
    {
        $this->client->request('POST', '/login/forgot', ['email' => IdentityFixtures::EMAIL, '_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->ask(IdentityFixtures::EMAIL);
        $this->client->request('POST', $this->linkIn($this->mails[0]), ['newPassword' => self::NEW_PASSWORD, '_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue(password_verify(IdentityFixtures::PASSWORD, (string) $this->user()->passwordHash()));
    }

    public function testWithoutSystemMailTheSignInPageOffersNoResetAndTheFormSaysWhy(): void
    {
        self::getContainer()->set(SystemMailer::class, new RecordingSystemMailer(new SystemMailUnavailable()));

        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('#forgot-password');

        $this->client->request('GET', '/login/forgot');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-password-forgot="unavailable"]', 'Tato instalace neumí posílat e-maily.');
        self::assertSelectorNotExists('[data-password-forgot] form');
    }

    /**
     * Pages before sign-in are in the installation's language (Czech in the tests); the mail and
     * the page of its link are in the person's.
     */
    public function testTheMailAndItsPageAreInThePersonsLanguage(): void
    {
        $this->ask(IdentityFixtures::EMAIL);
        self::assertSelectorTextContains('h1', 'Zkontrolujte e-mail');
        self::assertSame('en', $this->mails[0]->locale);
        $this->client->request('GET', $this->linkIn($this->mails[0]));
        self::assertSelectorTextContains('h1', 'Set a new password');

        $user = $this->user();
        $user->changeLocale('cs');
        $this->browser->em()->flush();
        $this->ask(IdentityFixtures::EMAIL);

        self::assertSame('cs', $this->mails[1]->locale);
        self::assertSame('Nastavte si nové heslo do Foresi', $this->mails[1]->subject);
        self::assertStringContainsString('Dobrý den, Example Company, někdo požádal o nastavení nového hesla k vašemu účtu testing@example.com v Foresi.', $this->mails[1]->text);
    }

    public function testGuessingLinksIsLimitedPerClient(): void
    {
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $this->client->request('GET', '/login/reset/'.str_repeat('a', 42).$attempt % 10);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('GET', '/login/reset/'.str_repeat('b', 43));

        self::assertResponseStatusCodeSame(429);
    }

    private function ask(string $email): void
    {
        $crawler = $this->client->request('GET', '/login/forgot');
        $this->client->submit($crawler->filter('[data-password-forgot] form')->form(['email' => $email]));
        $this->collectMails();
    }

    private function signIn(string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['_username' => IdentityFixtures::EMAIL, '_password' => $password]));
    }

    private function linkIn(SystemMail $mail, bool $absolute = false): string
    {
        self::assertSame(1, preg_match('#http://localhost(/login/reset/[A-Za-z0-9_-]{43})#', $mail->text, $match));

        return $absolute ? $match[0] : $match[1];
    }

    private function user(): User
    {
        $this->browser->em()->clear();

        return self::getContainer()->get(UserRepository::class)->findByEmail(IdentityFixtures::EMAIL) ?? throw new \LogicException('The user is missing.');
    }

    /**
     * The mail transport is reset with the kernel's services between requests, so
     * the mails are collected after the request that sends.
     */
    private function collectMails(): void
    {
        $transport = self::getContainer()->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SystemMail) {
                $this->mails[] = $envelope->getMessage();
            }
        }
        $transport->reset();
    }
}

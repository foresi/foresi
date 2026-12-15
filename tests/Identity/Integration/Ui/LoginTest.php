<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class LoginTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // The test database lives in memory, so every request must share the kernel.
        $this->client->disableReboot();

        $fixtures = new IdentityFixtures(self::getContainer()->get('doctrine.orm.entity_manager'));
        $fixtures->rebuildSchema();
        $fixtures->join($fixtures->user());
    }

    public function testLoginWithValidCredentialsRedirectsToDashboard(): void
    {
        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', self::getContainer()->get('translator')->trans('dashboard.title', [], null, 'en'));
        self::assertSelectorTextContains('body', IdentityFixtures::EMAIL);
    }

    public function testLoginIsCaseInsensitiveOnTheEmail(): void
    {
        $this->submit('Testing@Example.COM', IdentityFixtures::PASSWORD);

        self::assertResponseRedirects('/');
    }

    public function testLoginRejectsWrongPassword(): void
    {
        $this->submit(IdentityFixtures::EMAIL, 'wrong-password');

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('[role="alert"]');
        self::assertSelectorExists('form input[name="_password"]');
    }

    public function testAFailedLoginMarksBothFieldsKeepsTheEmailAndFocusesTheFirst(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertNotNull($crawler->filter('form')->attr('novalidate'));
        self::assertNull($crawler->filter('#username')->attr('aria-invalid'));
        self::assertSame('Přihlášení · Foresi', $crawler->filter('title')->text());

        $this->submit(IdentityFixtures::EMAIL, 'wrong-password');
        $crawler = $this->client->followRedirect();

        // The message stays where it was; both fields point at it, as the sign-in names no single field.
        self::assertSame('Chyba: Přihlášení · Foresi', $crawler->filter('title')->text());
        self::assertSame('login-error', $crawler->filter('[role="alert"]')->attr('id'));
        foreach (['username', 'password'] as $id) {
            self::assertSame('true', $crawler->filter('#'.$id)->attr('aria-invalid'));
            self::assertSame('login-error', $crawler->filter('#'.$id)->attr('aria-describedby'));
            self::assertStringContainsString('border-badge-red-text', (string) $crawler->filter('#'.$id)->attr('class'));
        }
        self::assertSame(['username'], $crawler->filter('[autofocus]')->each(static fn (Crawler $control): string => (string) $control->attr('id')));
        self::assertSame(IdentityFixtures::EMAIL, $crawler->filter('#username')->attr('value'));
        self::assertNull($crawler->filter('form button[type="submit"]')->attr('disabled'));
    }

    public function testLoginRejectsUnknownUser(): void
    {
        $this->submit(IdentityFixtures::EMAIL, 'wrong-password');
        $this->client->followRedirect();
        $wrongPassword = $this->client->getCrawler()->filter('[role="alert"]')->text();

        $this->submit('nobody@example.com', IdentityFixtures::PASSWORD);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        // Same message, so the form does not reveal which e-mails exist.
        self::assertSelectorTextSame('[role="alert"]', $wrongPassword);
    }

    public function testLoginRejectsAnInvalidCsrfToken(): void
    {
        $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            '_username' => IdentityFixtures::EMAIL,
            '_password' => IdentityFixtures::PASSWORD,
            '_csrf_token' => 'forged',
        ]);

        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testDashboardRequiresLogin(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('http://localhost/login');
    }

    public function testLoginFormCarriesACsrfToken(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_csrf_token"]');
    }

    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        $this->submit(IdentityFixtures::EMAIL, 'wrong-password');
        $this->client->followRedirect();
        $wrongPassword = $this->client->getCrawler()->filter('[role="alert"]')->text();
        for ($i = 1; $i < 5; ++$i) {
            $this->submit(IdentityFixtures::EMAIL, 'wrong-password');
        }

        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        // The throttling message is a different one than the plain bad-credentials message.
        self::assertNotSame($wrongPassword, $this->client->getCrawler()->filter('[role="alert"]')->text());
    }

    public function testKeepMeSignedInOutlastsTheSession(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertSame('_remember_me', $crawler->filter('#remember-me')->attr('name'));
        self::assertNull($crawler->filter('#remember-me')->attr('checked'));

        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD, keepSignedIn: true);
        self::assertResponseRedirects('/');
        $cookie = $this->client->getCookieJar()->get('remember_me');
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());
        // 30 days, give or take the test's own seconds.
        self::assertEqualsWithDelta(time() + 2592000, (int) $cookie->getExpiresTime(), 60);

        // The browser was closed, or the session expired on the server: the cookie signs in again.
        $this->endSession();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    public function testWithoutKeepMeSignedInTheSignInEndsWithTheSession(): void
    {
        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD);
        self::assertNull($this->client->getCookieJar()->get('remember_me'));

        $this->endSession();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testANewPasswordEndsAKeptSignIn(): void
    {
        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD, keepSignedIn: true);
        $user = $this->user();
        $user->changePassword(password_hash('another-long-password', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->users()->save($user);

        $this->endSession();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testEndingEverySessionEndsAKeptSignIn(): void
    {
        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD, keepSignedIn: true);
        $user = $this->user();
        $user->endSessions();
        $this->users()->save($user);

        $this->endSession();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testSigningOutForgetsAKeptSignIn(): void
    {
        $this->submit(IdentityFixtures::EMAIL, IdentityFixtures::PASSWORD, keepSignedIn: true);
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('form[action="/logout"]')->form());

        self::assertNull($this->client->getCookieJar()->get('remember_me'));
        $this->client->request('GET', '/');
        self::assertResponseRedirects('http://localhost/login');
    }

    private function submit(string $email, string $password, bool $keepSignedIn = false): void
    {
        $crawler = $this->client->request('GET', '/login');
        $values = ['_username' => $email, '_password' => $password];
        if ($keepSignedIn) {
            $values['_remember_me'] = '1';
        }
        $this->client->submit($crawler->filter('form button[type="submit"]')->form($values));
    }

    private function endSession(): void
    {
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->client->getCookieJar()->expire('PHPSESSID');
    }

    private function user(): User
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        return $this->users()->findByEmail(IdentityFixtures::EMAIL) ?? throw new \LogicException('The fixture user is missing.');
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}

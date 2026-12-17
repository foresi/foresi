<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Application\Provider\ExternalIdentities;
use Foresi\Identity\Application\Provider\ProviderIdentity;
use Foresi\Identity\Application\Provider\SignInProviders;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\OpenId\FacileOpenIdProvider;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SystemMail;
use Foresi\Tests\Identity\Support\FakeOpenIdProvider;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * An account without a password (ADR 0060): it signs in with a provider only,
 * sets a first password in its profile after signing in at the provider again,
 * or with "Forgot password", and keeps its last way in. The owner may turn off
 * a provider that is someone's only way in, and is told whom it leaves; removing
 * it is refused.
 */
final class PasswordlessAccountTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string ISSUER = 'https://login.example.com';
    private const string EMAIL = 'pat@example.com';
    private const string PASSWORD = 'a-first-and-long-password';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private FakeOpenIdProvider $openId;
    private SignInProvider $provider;
    private ExternalIdentity $identity;

    protected function setUp(): void
    {
        self::mockTime('2026-12-17 10:00:00');
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->openId = new FakeOpenIdProvider();
        $this->openId->issuers = [self::ISSUER => self::ISSUER];
        self::getContainer()->set(FacileOpenIdProvider::class, $this->openId);
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $this->browser->seed();
        $pat = new User(self::EMAIL, null, 'Pat Example', 'en');
        $this->browser->em()->persist($pat);
        $this->browser->em()->flush();
        $this->browser->fixtures->join($pat, Role::Member);
        $this->provider = new SignInProvider('Okta', SignInProviderKind::Oidc, self::ISSUER, self::ISSUER, 'client-1', self::getContainer()->get(Sealer::class)->seal('secret-1'), new \DateTimeImmutable());
        self::getContainer()->get(SignInProviders::class)->save($this->provider);
        $this->identity = new ExternalIdentity($pat->id(), $this->provider->id(), self::ISSUER, 'subject-pat', null, 'pat@login.example.com', new \DateTimeImmutable());
        self::getContainer()->get(ExternalIdentities::class)->save($this->identity);
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-pat', null, 'pat@login.example.com');
    }

    public function testNoPasswordSignsInAnAccountWithoutOne(): void
    {
        $this->signInWithPassword('anything-at-all-long');

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('#login-error');
        self::assertNull($this->pat()->passwordHash());
    }

    public function testAPersonWithoutAPasswordSetsOneAfterSigningInAtTheProviderAgain(): void
    {
        $this->signInWithProvider();
        self::assertResponseRedirects('/');

        $crawler = $this->client->request('GET', '/account/password');
        self::assertSelectorTextContains('[data-password]', 'Not set');
        self::assertSelectorNotExists('#password-change');
        self::assertSame('/account/password/set', $crawler->filter('#password-set')->attr('href'));
        $this->client->request('GET', '/account/password/change');
        self::assertResponseRedirects('/account/password/set');

        // The sign-in opened the window; once it has passed, the page asks again.
        self::mockTime('+16 minutes');
        $this->client->request('GET', '/account/password/set');
        self::assertResponseRedirects('/account/confirm?reason=password&target=/account/password/set');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-reauthenticate-passwordless]', 'You are about to set a password for your account.');
        self::assertSelectorTextContains('[data-reauthenticate-passwordless]', 'You have no password or authenticator app, so sign in again with a provider your account is linked to.');
        self::assertSelectorNotExists('#reauth-secret');
        $button = $crawler->filter('#reauth-provider-1');
        self::assertSame('Continue with Okta', trim($button->text()));

        $this->client->request('GET', (string) $button->attr('href'));
        self::assertResponseRedirects();
        $this->answer();
        self::assertResponseRedirects('/account/password/set');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#password-set-form')->form(['newPassword' => self::PASSWORD]));
        self::assertResponseRedirects('/account/password');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Your password is set.');
        self::assertSelectorExists('#password-change');
        self::assertTrue(password_verify(self::PASSWORD, (string) $this->pat()->passwordHash()));

        $this->client->getCookieJar()->clear();
        $this->signInWithPassword(self::PASSWORD);
        self::assertResponseRedirects('/');
    }

    public function testAConfirmationWithAnAccountOfSomeoneElseOpensNothing(): void
    {
        $this->signInWithProvider();
        self::mockTime('+16 minutes');
        $this->client->request('GET', '/account/confirm/provider/'.$this->provider->id().'?'.http_build_query(['reason' => 'password', 'target' => '/account/password/set']));

        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-other', null, null);
        $this->answer();

        self::assertResponseRedirects('/account/confirm?target=/account/password/set');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'This account is not linked to anyone here.');
        $this->client->request('GET', '/account/password/set');
        self::assertResponseRedirects('/account/confirm?reason=password&target=/account/password/set');
    }

    public function testForgotPasswordSetsAFirstPassword(): void
    {
        $crawler = $this->client->request('GET', '/login/forgot');
        $this->client->submit($crawler->filter('[data-password-forgot] form')->form(['email' => self::EMAIL]));
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame(1, preg_match('#http://localhost(/login/reset/[A-Za-z0-9_-]{43})#', $mails[0]->text, $match));

        $crawler = $this->client->request('GET', $match[1]);
        $this->client->submit($crawler->filter('#password-reset-form')->form(['newPassword' => self::PASSWORD]));
        self::assertResponseRedirects('/login');

        self::assertTrue(password_verify(self::PASSWORD, (string) $this->pat()->passwordHash()));
        $this->signInWithPassword(self::PASSWORD);
        self::assertResponseRedirects('/');
    }

    public function testTheLastLinkedAccountIsNotUnlinked(): void
    {
        $this->signInWithProvider();

        $crawler = $this->client->request('GET', '/account/linked-accounts/'.$this->identity->id().'/unlink');
        $this->client->submit($crawler->filter('#linked-account-unlink-form')->form());

        self::assertResponseRedirects('/account/linked-accounts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'This account is the only way you sign in. Set a password first, then unlink it.');
        self::assertCount(1, self::getContainer()->get(ExternalIdentities::class)->of($this->pat()->id()));
    }

    public function testTheOwnerTurnsOffAProviderThatIsSomeonesOnlyWayInAndIsToldWhom(): void
    {
        $this->browser->signIn();

        $this->client->request('GET', '/settings/sign-in-providers/'.$this->provider->id().'/edit');
        self::assertSelectorTextContains('[data-only-through]', 'Pat Example (pat@example.com)');

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/'.$this->provider->id().'/turn/off');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-only-through]', '1 person signs in only through this provider');
        self::assertSelectorTextContains('[data-only-through]', '"Forgot password"');
        self::assertSelectorTextContains('[data-only-through]', 'Pat Example (pat@example.com)');
        $this->client->submit($crawler->filter('#provider-turn-form')->form());
        self::assertResponseRedirects('/settings/sign-in-providers');
        self::assertFalse($this->stored()->isEnabled());

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/'.$this->provider->id().'/remove');
        self::assertSelectorTextContains('[data-only-through]', 'so it cannot be removed');
        self::assertSelectorNotExists('#provider-remove');
        $this->client->request('POST', '/settings/sign-in-providers/'.$this->provider->id().'/remove', ['_token' => $crawler->filter('#provider-remove-form input[name="_token"]')->attr('value')]);
        self::assertResponseStatusCodeSame(409);
        self::assertCount(1, self::getContainer()->get(ExternalIdentities::class)->of($this->pat()->id()));

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/'.$this->provider->id().'/turn/on');
        self::assertSelectorNotExists('[data-only-through]');
        $this->client->submit($crawler->filter('#provider-turn-form')->form());
        self::assertResponseRedirects('/settings/sign-in-providers');
        self::assertTrue($this->stored()->isEnabled());
    }

    private function signInWithProvider(): void
    {
        $this->client->request('GET', '/login/provider/'.$this->provider->id());
        $this->answer();
    }

    /**
     * The provider's answer to the attempt the last response sent the person on.
     */
    private function answer(): void
    {
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('GET', '/login/provider/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
    }

    private function signInWithPassword(string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['_username' => self::EMAIL, '_password' => $password]));
    }

    private function pat(): User
    {
        $this->browser->em()->clear();

        return self::getContainer()->get(UserRepository::class)->findByEmail(self::EMAIL) ?? throw new \LogicException('Pat is missing.');
    }

    private function stored(): SignInProvider
    {
        $this->browser->em()->clear();

        return self::getContainer()->get(SignInProviders::class)->get($this->provider->id()) ?? throw new \LogicException('The provider is missing.');
    }

    /**
     * @return list<SystemMail>
     */
    private function mails(): array
    {
        $transport = self::getContainer()->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $mails = [];
        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SystemMail) {
                $mails[] = $envelope->getMessage();
            }
        }

        return $mails;
    }
}

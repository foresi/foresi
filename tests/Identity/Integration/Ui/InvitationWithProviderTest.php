<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Application\Invitations;
use Foresi\Identity\Application\Provider\ExternalIdentities;
use Foresi\Identity\Application\Provider\ProviderIdentity;
use Foresi\Identity\Application\Provider\SignInProviders;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\InvitationToken;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\OpenId\FacileOpenIdProvider;
use Foresi\Identity\Integration\Ui\Security\ProviderMfaToken;
use Foresi\Shared\Application\Sealer;
use Foresi\Tests\Identity\Support\FakeOpenIdProvider;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Accepting an invitation with a sign-in provider (ADR 0060), with two-factor
 * sign-in required: the provider vouches for the invited person, who then
 * chooses only a password, and the account at the provider is linked to the new
 * one, never matched by its e-mail. The provider's multi-factor sign-in counts
 * as the second factor only when the owner trusts it and it was used.
 */
final class InvitationWithProviderTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string ISSUER = 'https://login.example.com';
    private const string PASSWORD = 'a-long-password-1';

    private KernelBrowser $client;
    private FakeOpenIdProvider $openId;
    private User $owner;
    private string $token;

    protected function setUp(): void
    {
        $_SERVER['APP_REQUIRE_2FA'] = $_ENV['APP_REQUIRE_2FA'] = 'true';
        self::mockTime('2026-12-16 09:00:00');
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->openId = new FakeOpenIdProvider();
        $this->openId->issuers = [self::ISSUER => self::ISSUER];
        self::getContainer()->set(FacileOpenIdProvider::class, $this->openId);
        $browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $this->owner = $browser->seed();
        $this->token = InvitationToken::generate();
        $invitations = self::getContainer()->get(Invitations::class);
        $invitations->add(new Invitation('new@example.com', 'New Person', Role::Member, null, $this->owner->id(), 'en', InvitationToken::hash($this->token), new \DateTimeImmutable()));
        $invitations->flush();
    }

    protected function tearDown(): void
    {
        $_SERVER['APP_REQUIRE_2FA'] = $_ENV['APP_REQUIRE_2FA'] = 'false';
        parent::tearDown();
    }

    public function testTheInvitationOffersEachProviderThatIsOn(): void
    {
        $crawler = $this->client->request('GET', '/invitation/'.$this->token);
        self::assertSelectorNotExists('[data-sign-in-providers]');

        $provider = $this->stored();
        $this->stored('Off', 'https://off.example.com', enabled: false);
        $crawler = $this->client->request('GET', '/invitation/'.$this->token);

        self::assertCount(1, $crawler->filter('[data-sign-in-providers] a'));
        self::assertSame('/invitation/'.$this->token.'/provider/'.$provider->id(), $crawler->filter('#invitation-provider-1')->attr('href'));
        self::assertSelectorTextContains('#invitation-provider-1', 'Continue with Okta');
    }

    public function testAnInvitedPersonAcceptsWithAProviderAndAPassword(): void
    {
        $provider = $this->stored();
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, 'someone@login.example.com', 'Name At Provider', ['pwd', 'mfa']);

        $crawler = $this->through($provider);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Okta account someone@login.example.com will be linked');
        self::assertSame('Name At Provider', $crawler->filter('#name')->attr('value'));
        self::assertNull($this->users()->findByEmail('new@example.com'), 'Nothing is made before the password.');

        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['password' => self::PASSWORD, 'password_repeat' => 'another-password-1']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#password_repeat-error', 'The passwords do not match.');

        $this->client->submit($this->client->getCrawler()->filter('form button[type="submit"]')->form(['password' => self::PASSWORD, 'password_repeat' => self::PASSWORD]));
        self::assertResponseRedirects('/');

        $user = $this->users()->findByEmail('new@example.com');
        self::assertInstanceOf(User::class, $user);
        self::assertSame('Name At Provider', $user->displayName());
        self::assertTrue(password_verify(self::PASSWORD, $user->passwordHash()));
        $identities = self::getContainer()->get(ExternalIdentities::class)->of($user->id());
        self::assertCount(1, $identities);
        self::assertSame('subject-1', $identities[0]->subject());
        self::assertSame($provider->id(), $identities[0]->providerId());
        // The owner does not trust the provider's multi-factor sign-in: the app comes first.
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/two-factor');
        self::assertNotInstanceOf(ProviderMfaToken::class, self::getContainer()->get(TokenStorageInterface::class)->getToken());

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/invitation/'.$this->token);
        self::assertResponseStatusCodeSame(410);
    }

    public function testATrustedProviderThatUsedMultiFactorSignInIsTheSecondFactor(): void
    {
        $provider = $this->stored(trusted: true);
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null, null, ['pwd', 'mfa']);

        $crawler = $this->through($provider);
        self::assertSame('New Person', $crawler->filter('#name')->attr('value'), 'Without a name from the provider, the invitation\'s.');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['password' => self::PASSWORD, 'password_repeat' => self::PASSWORD]));
        self::assertResponseRedirects('/');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertInstanceOf(ProviderMfaToken::class, self::getContainer()->get(TokenStorageInterface::class)->getToken());
        $this->client->request('GET', '/settings/people');
        self::assertResponseIsSuccessful();
    }

    public function testALinkedPersonSignsInWithATrustedProviderWithoutACode(): void
    {
        $this->owner->enrolTwoFactor(self::getContainer()->get(Sealer::class)->seal('JBSWY3DPEHPK3PXP'), ['recovery-hash']);
        $this->users()->save($this->owner);
        $provider = $this->stored(trusted: true);
        self::getContainer()->get(ExternalIdentities::class)->save(new ExternalIdentity($this->owner->id(), $provider->id(), self::ISSUER, 'subject-9', null, null, new \DateTimeImmutable()));

        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-9', null, null, null, ['pwd']);
        $this->signInThrough($provider);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/login/code', message: 'A sign-in without multi-factor at the provider still asks for the code.');

        $this->client->getCookieJar()->clear();
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-9', null, null, null, ['pwd', 'mfa']);
        $this->signInThrough($provider);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testAnAccountLinkedToSomeoneElseIsRefusedOnTheInvitation(): void
    {
        $provider = $this->stored();
        self::getContainer()->get(ExternalIdentities::class)->save(new ExternalIdentity($this->owner->id(), $provider->id(), self::ISSUER, 'subject-1', null, null, new \DateTimeImmutable()));
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, 'new@example.com');

        $this->through($provider);

        self::assertSelectorTextContains('#invitation-error', 'This account is linked to someone else already.');
        self::assertSelectorExists('#password_repeat');
        self::assertSelectorExists('#invitation-provider-1');
    }

    public function testThePersonMayGoBackToAPasswordOnly(): void
    {
        $provider = $this->stored();
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null);
        $crawler = $this->through($provider);

        $this->client->click($crawler->filter('#invitation-without-provider')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#invitation-provider-1');
        $this->client->request('GET', '/invitation/'.$this->token);
        self::assertSelectorNotExists('#invitation-without-provider');
    }

    public function testTheAccountAtTheProviderIsKeptForTenMinutes(): void
    {
        $provider = $this->stored();
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null);
        $this->through($provider);

        self::mockTime('+11 minutes');
        $this->client->request('GET', '/invitation/'.$this->token);

        self::assertSelectorNotExists('#invitation-without-provider');
        self::assertSelectorExists('#invitation-provider-1');
    }

    public function testAProviderTurnedOffIsNotOffered(): void
    {
        $provider = $this->stored(enabled: false);

        $this->client->request('GET', '/invitation/'.$this->token.'/provider/'.$provider->id());

        self::assertResponseRedirects('/invitation/'.$this->token);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#invitation-error', 'This provider is not available.');
    }

    public function testAnInvitationThatIsGoneSendsNoOneToTheProvider(): void
    {
        $provider = $this->stored();

        $this->client->request('GET', '/invitation/'.InvitationToken::generate().'/provider/'.$provider->id());

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->openId->exchanges);
    }

    private function through(SignInProvider $provider): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->request('GET', '/invitation/'.$this->token.'/provider/'.$provider->id());
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('GET', '/login/provider/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
        self::assertResponseRedirects('/invitation/'.$this->token);

        return $this->client->followRedirect();
    }

    private function signInThrough(SignInProvider $provider): void
    {
        $this->client->request('GET', '/login/provider/'.$provider->id());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('GET', '/login/provider/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
    }

    private function stored(string $name = 'Okta', string $issuer = self::ISSUER, bool $enabled = true, bool $trusted = false): SignInProvider
    {
        $provider = new SignInProvider($name, SignInProviderKind::Oidc, $issuer, $issuer, 'client-1', self::getContainer()->get(Sealer::class)->seal('secret-1'), new \DateTimeImmutable());
        $provider->change($name, 'client-1', $enabled, $trusted);
        self::getContainer()->get(SignInProviders::class)->save($provider);

        return $provider;
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}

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
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Sign-in providers over HTTP (ADR 0060): an owner sets them up, the sign-in
 * page offers each one that is on, and a person links their account in their
 * profile before it signs them in.
 */
final class SignInProviderTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string ISSUER = 'https://accounts.google.com';
    private const string CALLBACK = 'http://localhost/login/provider/callback';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private FakeOpenIdProvider $openId;
    private User $me;

    /** @var list<SystemMail> */
    private array $mails = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-15 09:00:00');
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->openId = new FakeOpenIdProvider();
        $this->openId->issuers = [self::ISSUER => self::ISSUER];
        self::getContainer()->set(FacileOpenIdProvider::class, $this->openId);
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $this->me = $this->browser->seed();
    }

    public function testAnOwnerAddsChangesAndRemovesAProvider(): void
    {
        $this->browser->signIn();

        $crawler = $this->client->request('GET', '/settings/sign-in-providers');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Sign-in providers');
        self::assertSelectorExists('[data-providers-empty]');
        self::assertStringContainsString('/login/provider/callback', $crawler->filter('#provider-callback')->text());

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/new');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-provider-kinds] a'));

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/new?kind=google');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#provider-issuer');
        $this->client->submit($crawler->filter('#provider-form')->form(['name' => 'Google', 'client_id' => 'client-1', 'client_secret' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Enter the client secret.');
        $this->client->submit($this->client->getCrawler()->filter('#provider-form')->form(['name' => 'Google', 'client_id' => 'client-1', 'client_secret' => 'secret-1']));
        self::assertResponseRedirects('/settings/sign-in-providers');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Google is added.');
        $provider = $this->provider();
        self::assertSame(self::ISSUER, $provider->issuer());
        self::assertSame('secret-1', self::getContainer()->get(Sealer::class)->open($provider->clientSecretSealed()));
        self::assertFalse($provider->trustsProviderMfa(), 'The provider\'s multi-factor sign-in is not trusted unless the owner says so.');
        self::assertSelectorTextContains('[data-providers] tbody', 'Google');

        // The issuer of another kind is read from its own address.
        $crawler = $this->client->request('GET', '/settings/sign-in-providers/new?kind=oidc');
        $this->client->submit($crawler->filter('#provider-form')->form(['name' => 'Okta', 'issuer' => 'https://id.example.com', 'client_id' => 'client-1', 'client_secret' => 'secret-1']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'The provider\'s configuration could not be read.');

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/'.$provider->id().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#provider-form')->form(['name' => 'Work Google', 'client_id' => 'client-2', 'client_secret' => '']);
        $enabled = $form['enabled'];
        self::assertInstanceOf(ChoiceFormField::class, $enabled);
        $enabled->untick();
        $trusted = $form['trusts_mfa'];
        self::assertInstanceOf(ChoiceFormField::class, $trusted);
        self::assertNull($trusted->getValue());
        $trusted->tick();
        $this->client->submit($form);
        self::assertResponseRedirects('/settings/sign-in-providers');
        $provider = $this->provider();
        self::assertSame('Work Google', $provider->name());
        self::assertSame('client-2', $provider->clientId());
        self::assertFalse($provider->isEnabled());
        self::assertTrue($provider->trustsProviderMfa());
        self::assertSame('secret-1', self::getContainer()->get(Sealer::class)->open($provider->clientSecretSealed()));
        self::assertNotNull($this->client->request('GET', '/settings/sign-in-providers/'.$provider->id().'/edit')->filter('#provider-trusts-mfa')->attr('checked'));

        $crawler = $this->client->request('GET', '/settings/sign-in-providers/'.$provider->id().'/remove');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#provider-remove-form')->form());
        self::assertResponseRedirects('/settings/sign-in-providers');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Work Google is removed');
        self::assertSame([], self::getContainer()->get(SignInProviders::class)->all());
    }

    public function testOnlyAnOwnerSetsUpProviders(): void
    {
        $member = $this->browser->fixtures->user('member@example.com');
        $this->browser->fixtures->join($member, Role::Member);
        $provider = $this->stored();
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['_username' => 'member@example.com', '_password' => IdentityFixtures::PASSWORD]));

        foreach (['/settings/sign-in-providers', '/settings/sign-in-providers/new?kind=google', '/settings/sign-in-providers/'.$provider->id().'/edit', '/settings/sign-in-providers/'.$provider->id().'/remove'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testTheSignInPageOffersEachProviderThatIsOn(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('[data-sign-in-providers]');

        $provider = $this->stored();
        $this->stored('Off', 'https://id.example.com', enabled: false);
        $crawler = $this->client->request('GET', '/login');

        self::assertCount(1, $crawler->filter('[data-sign-in-providers] a'));
        self::assertSame('/login/provider/'.$provider->id(), $crawler->filter('#sign-in-provider-1')->attr('href'));
        self::assertSame('false', $crawler->filter('#sign-in-provider-1')->attr('data-turbo'));
    }

    public function testALinkedAccountSignsItsPersonIn(): void
    {
        $provider = $this->stored();
        $this->linked($provider, 'subject-1');
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, 'person@gmail.example.com');

        $this->signInThrough($provider);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame(self::CALLBACK, $this->openId->exchanges[0]['redirect']);
        self::assertSame(['code' => 'code-1', 'state' => $this->openId->exchanges[0]['attempt']->state], $this->openId->exchanges[0]['response'], 'Only the plain values of the answer are passed on.');
    }

    public function testASignInGoesBackToThePageThatAskedForIt(): void
    {
        $provider = $this->stored();
        $this->linked($provider, 'subject-1');
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null);
        $this->client->request('GET', '/account/profile');
        self::assertResponseRedirects();

        $this->signInThrough($provider);

        self::assertResponseRedirects('http://localhost/account/profile');
    }

    public function testAPersonWithAnAuthenticatorAppStillEntersItsCode(): void
    {
        $this->me->enrolTwoFactor(self::getContainer()->get(Sealer::class)->seal('JBSWY3DPEHPK3PXP'), ['recovery-hash']);
        self::getContainer()->get(UserRepository::class)->save($this->me);
        $provider = $this->stored();
        $this->linked($provider, 'subject-1');
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null);

        $this->signInThrough($provider);

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseRedirects('/login/code');
    }

    public function testAnAccountLinkedToNoOneIsRefusedOnTheSignInPage(): void
    {
        $provider = $this->stored();
        // The same e-mail address is not enough.
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, IdentityFixtures::EMAIL);

        $this->signInThrough($provider);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        // A guest's sign-in page is in the instance's language.
        self::assertSelectorTextContains('#login-error', 'Tento účet tu není propojený s nikým.');
        $this->client->request('GET', '/account/profile');
        self::assertResponseRedirects();
    }

    public function testAnAnswerWithoutItsAttemptIsRefused(): void
    {
        $this->stored();

        $this->client->request('GET', '/login/provider/callback?code=code-1&state=forged');

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#login-error', 'Přihlášení u poskytovatele trvalo moc dlouho');
        self::assertSame([], $this->openId->exchanges);
    }

    public function testAPersonLinksAndUnlinksAnAccountAndHearsOfIt(): void
    {
        $provider = $this->stored();
        $this->browser->signIn();

        $crawler = $this->client->request('GET', '/account/linked-accounts');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-linked-accounts-empty]');
        $crawler = $this->client->request('GET', '/account/linked-accounts/link');
        self::assertResponseIsSuccessful();
        $start = (string) $crawler->filter('#link-provider-1')->attr('href');
        self::assertSame('/account/linked-accounts/link/'.$provider->id(), $start);

        $this->client->request('GET', $start);
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::ISSUER.'/authorize?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, 'person@gmail.example.com');
        $this->client->request('GET', '/login/provider/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
        $this->collectMails();

        self::assertResponseRedirects('/account/linked-accounts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The account is linked.');
        self::assertSelectorTextContains('[data-linked-accounts] tbody', 'person@gmail.example.com');
        $identity = self::getContainer()->get(ExternalIdentities::class)->of($this->me->id())[0];
        self::assertSame('subject-1', $identity->subject());
        // The answer is used once.
        $this->client->request('GET', '/login/provider/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
        self::assertResponseRedirects('/account/linked-accounts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The sign-in at the provider took too long or was used already.');
        self::assertCount(1, $this->openId->exchanges);
        self::assertCount(1, $this->mails);
        self::assertSame(IdentityFixtures::EMAIL, $this->mails[0]->to);
        self::assertStringContainsString('person@gmail.example.com', $this->mails[0]->text);

        $crawler = $this->client->request('GET', '/account/linked-accounts/'.$identity->id().'/unlink');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#linked-account-unlink-form')->form());
        $this->collectMails();
        self::assertResponseRedirects('/account/linked-accounts');
        self::assertSame([], self::getContainer()->get(ExternalIdentities::class)->of($this->me->id()));
        self::assertCount(2, $this->mails);
    }

    public function testLinkingAsksThePersonToConfirmItIsThemAfterTheWindow(): void
    {
        $provider = $this->stored();
        $this->browser->signIn();
        self::mockTime('+15 minutes');

        $this->client->request('GET', '/account/linked-accounts/link/'.$provider->id());

        self::assertResponseRedirects();
        self::assertStringStartsWith('/account/confirm?reason=linked_account', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testNobodyUnlinksAnotherPersonsAccount(): void
    {
        $provider = $this->stored();
        $other = $this->browser->fixtures->user('colleague@example.com');
        $this->browser->fixtures->join($other);
        $identity = $this->linked($provider, 'subject-1', $other);
        $this->browser->signIn();

        $this->client->request('POST', '/account/linked-accounts/'.$identity->id().'/unlink', ['_token' => 'whatever']);

        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, self::getContainer()->get(ExternalIdentities::class)->of($other->id()));
    }

    private function signInThrough(SignInProvider $provider): void
    {
        $this->client->request('GET', '/login/provider/'.$provider->id());
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('GET', '/login/provider/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state'], 'extra' => ['x']]));
    }

    private function stored(string $name = 'Google', string $issuer = self::ISSUER, bool $enabled = true): SignInProvider
    {
        $provider = new SignInProvider($name, self::ISSUER === $issuer ? SignInProviderKind::Google : SignInProviderKind::Oidc, $issuer, $issuer, 'client-1', self::getContainer()->get(Sealer::class)->seal('secret-1'), new \DateTimeImmutable());
        if (!$enabled) {
            $provider->change($name, 'client-1', false, false);
        }
        self::getContainer()->get(SignInProviders::class)->save($provider);

        return $provider;
    }

    private function linked(SignInProvider $provider, string $subject, ?User $user = null): ExternalIdentity
    {
        $identity = new ExternalIdentity(($user ?? $this->me)->id(), $provider->id(), $provider->issuer(), $subject, null, null, new \DateTimeImmutable());
        self::getContainer()->get(ExternalIdentities::class)->save($identity);

        return $identity;
    }

    private function provider(): SignInProvider
    {
        $em = $this->browser->em();
        $em->clear();
        $provider = $em->getRepository(SignInProvider::class)->findOneBy([]);
        self::assertInstanceOf(SignInProvider::class, $provider);

        return $provider;
    }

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

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Application\Passkey\ManagePasskeys;
use Foresi\Identity\Application\Passkey\Passkeys;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SystemMail;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Identity\Support\SoftwareAuthenticator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Passkeys over HTTP (ADR 0057): the sign-in page asks the browser for one and
 * lets in the person it names without the code, and the person adds, renames
 * and removes their passkeys in their account, after confirming it is them.
 */
final class PasskeyTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private User $me;

    /** @var list<SystemMail> */
    private array $mails = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-14 09:00:00');
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $this->me = $this->browser->seed();
    }

    public function testTheSignInPageOffersAPasskeyBesideThePassword(): void
    {
        $crawler = $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSame('username webauthn', $crawler->filter('input[name="_username"]')->attr('autocomplete'));
        // A guest's sign-in page is in the instance's language.
        self::assertSame('Přihlásit se přístupovým klíčem', trim($crawler->filter('#passkey-sign-in')->text()));
        self::assertSame('/login/passkey/options', $crawler->filter('[data-controller="passkey-sign-in"]')->attr('data-passkey-sign-in-options-url-value'));
        self::assertCount(1, $crawler->filter('form[action="/login/passkey"] input[name="credential"]'));
    }

    public function testTheOptionsAskForAnyPasskeyOfThisSiteWithUserVerification(): void
    {
        $this->client->request('POST', '/login/passkey/options');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $options = json_decode((string) $this->client->getResponse()->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);
        self::assertSame('localhost', $options['rpId']);
        self::assertSame('required', $options['userVerification']);
        self::assertEmpty($options['allowCredentials'] ?? []);
    }

    public function testAPasskeySignsInWithoutTheCodeOfTwoFactorSignIn(): void
    {
        $users = self::getContainer()->get(UserRepository::class);
        $this->me->enrolTwoFactor(self::getContainer()->get(Sealer::class)->seal('JBSWY3DPEHPK3PXP'), ['recovery-hash']);
        $users->save($this->me);
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->stored($authenticator);
        $authenticator->signCount = 1;

        $this->signInWith($authenticator);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertEquals(new \DateTimeImmutable('2026-12-14 09:00:00'), $this->passkey($passkey->id())?->lastUsedAt());
        // A sign-in with a passkey confirms it is the person: the window of re-authentication opens.
        $this->client->request('GET', '/account/passkeys/new');
        self::assertResponseIsSuccessful();
    }

    public function testAPasskeyThatIsNotStoredIsRefusedOnTheSignInPage(): void
    {
        $this->signInWith(new SoftwareAuthenticator());

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#login-error', 'Klíč vás nepřihlásil.');
        $this->client->request('GET', '/account/profile');
        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAnAnswerIsUsedOnce(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->stored($authenticator);
        $token = $this->signInToken();
        $this->client->request('POST', '/login/passkey/options');
        $answer = $authenticator->get((string) $this->client->getResponse()->getContent());
        $this->client->request('POST', '/login/passkey', ['_csrf_token' => $token, 'credential' => $answer]);
        self::assertResponseRedirects('/');
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/login');
        $this->client->request('POST', '/login/passkey', ['_csrf_token' => $this->signInToken(), 'credential' => $answer]);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#login-error', 'Klíč nebyl použit včas.');
    }

    public function testAnAnswerWithoutTheTokenOfTheSignInPageIsRefused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->stored($authenticator);
        $this->client->request('POST', '/login/passkey/options');

        $this->client->request('POST', '/login/passkey', ['_csrf_token' => 'forged', 'credential' => $authenticator->get((string) $this->client->getResponse()->getContent())]);

        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/account/profile');
        self::assertResponseRedirects();
    }

    public function testAPersonAddsRenamesAndRemovesAPasskeyAndHearsOfIt(): void
    {
        $this->browser->signIn();

        $crawler = $this->client->request('GET', '/account/passkeys');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Passkeys');
        self::assertSelectorExists('[data-passkeys-empty]');
        self::assertSame('/account/passkeys/new', $crawler->filter('#passkey-new')->attr('href'));
        self::assertNotNull($crawler->filter('#passkey-new')->attr('data-dialog'));

        $crawler = $this->client->request('GET', '/account/passkeys/new', server: ['HTTP_X_FORESI_DIALOG' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('dialog #passkey-form');
        $form = $crawler->filter('#passkey-form');
        $authenticator = new SoftwareAuthenticator();
        $this->client->request('POST', '/account/passkeys/new', [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'name' => 'Work laptop',
            'credential' => $authenticator->create((string) $form->attr('data-passkey-create-options-value')),
        ]);
        $this->collectMails();

        self::assertResponseRedirects('/account/passkeys');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The passkey Work laptop is added.');
        self::assertSame(['Work laptop'], $crawler->filter('[data-passkeys] tbody tr[data-id]')->each(static fn ($row): string => trim($row->filter('th, td')->first()->children()->first()->text())));
        self::assertSelectorTextContains('[data-passkeys] tbody', 'On one device');
        self::assertCount(1, $this->mails);
        self::assertSame(IdentityFixtures::EMAIL, $this->mails[0]->to);
        self::assertSame('A passkey was added to your Foresi account', $this->mails[0]->subject);
        self::assertStringContainsString('"Work laptop"', $this->mails[0]->text);
        $passkey = self::getContainer()->get(Passkeys::class)->of($this->me->id())[0];

        $crawler = $this->client->request('GET', '/account/passkeys/'.$passkey->id().'/rename');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->last()->form(['name' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Give the passkey a name.');
        $this->client->submit($this->client->getCrawler()->filter('form')->last()->form(['name' => 'Phone']));
        self::assertResponseRedirects('/account/passkeys');
        self::assertSame('Phone', $this->passkey($passkey->id())?->name());

        $crawler = $this->client->request('GET', '/account/passkeys/'.$passkey->id().'/remove');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Remove the passkey Phone?');
        $this->client->submit($crawler->filter('#passkey-remove')->form());
        $this->collectMails();
        self::assertResponseRedirects('/account/passkeys');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The passkey Phone is removed.');
        self::assertNull($this->passkey($passkey->id()));
        self::assertCount(2, $this->mails);
        self::assertSame('A passkey was removed from your Foresi account', $this->mails[1]->subject);
    }

    public function testAddingAndRemovingAskThePersonToConfirmItIsThemAfterTheWindow(): void
    {
        $passkey = $this->stored(new SoftwareAuthenticator());
        $this->browser->signIn();
        self::mockTime('+15 minutes');

        $this->client->request('GET', '/account/passkeys/new');
        self::assertResponseRedirects('/account/confirm?reason=passkey&target=/account/passkeys/new');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-reauthenticate]', 'passkey');

        $this->client->request('GET', '/account/passkeys/'.$passkey->id().'/remove');
        self::assertResponseRedirects();
        self::assertStringStartsWith('/account/confirm?reason=passkey', (string) $this->client->getResponse()->headers->get('Location'));

        // Renaming changes nothing that protects the account.
        $this->client->request('GET', '/account/passkeys/'.$passkey->id().'/rename');
        self::assertResponseIsSuccessful();
    }

    public function testNobodyReachesAnotherPersonsPasskey(): void
    {
        $other = $this->browser->fixtures->user('colleague@example.com');
        $this->browser->fixtures->join($other);
        $passkey = $this->stored(new SoftwareAuthenticator(), $other);
        $this->browser->signIn();

        $this->client->request('GET', '/account/passkeys/'.$passkey->id().'/rename');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/account/passkeys/'.$passkey->id().'/remove', ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->passkey($passkey->id()));
    }

    private function stored(SoftwareAuthenticator $authenticator, ?User $user = null): Passkey
    {
        $user ??= $this->me;
        $passkeys = self::getContainer()->get(ManagePasskeys::class);
        $challenge = $passkeys->begin($user->id());
        $passkey = $passkeys->add($user->id(), $challenge->state, $authenticator->create($challenge->options), 'Laptop');
        $transport = self::getContainer()->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        return $passkey;
    }

    private function signInWith(SoftwareAuthenticator $authenticator): void
    {
        $token = $this->signInToken();
        $this->client->request('POST', '/login/passkey/options');
        $this->client->request('POST', '/login/passkey', ['_csrf_token' => $token, 'credential' => $authenticator->get((string) $this->client->getResponse()->getContent())]);
    }

    private function signInToken(): string
    {
        return (string) $this->client->request('GET', '/login')->filter('form[action="/login/passkey"] input[name="_csrf_token"]')->attr('value');
    }

    private function passkey(string $id): ?Passkey
    {
        $em = $this->browser->em();
        $em->clear();

        return $em->find(Passkey::class, $id);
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

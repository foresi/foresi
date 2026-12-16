<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Application\BreachCheck;
use Foresi\Identity\Application\CompromisedPasswords;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\BreachedPasswords;
use Foresi\Shared\Application\SystemMail;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A password found in a known breach at sign-in is changed before the person
 * reaches any page; a clear one is not looked up again for 30 days.
 */
final class BreachedPasswordSignInTest extends WebTestCase
{
    private const string NEW_PASSWORD = 'a new long passphrase';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private BreachCheck $answer = BreachCheck::Clear;
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $this->browser->seed();
        $test = $this;
        self::getContainer()->set(BreachedPasswords::class, new readonly class($test) implements CompromisedPasswords {
            public function __construct(private BreachedPasswordSignInTest $test)
            {
            }

            public function check(string $password): BreachCheck
            {
                return $this->test->answer($password);
            }
        });
    }

    public function testAClearPasswordSignsInAndIsNotLookedUpAgainForThirtyDays(): void
    {
        $this->browser->signIn();

        self::assertResponseRedirects('/');
        self::assertSame([IdentityFixtures::PASSWORD], $this->asked());
        $checkedAt = $this->user()->passwordCheckedAt();
        self::assertNotNull($checkedAt);
        self::assertEqualsWithDelta(self::getContainer()->get(ClockInterface::class)->now()->getTimestamp(), $checkedAt->getTimestamp(), 5);
        $this->client->request('GET', '/account/profile');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/account/password/breached');
        self::assertResponseRedirects('/');

        $this->client->getCookieJar()->clear();
        $this->browser->signIn();
        self::assertCount(1, $this->asked());
    }

    public function testAnUnreachableListLetsThePersonIn(): void
    {
        $this->answer = BreachCheck::Unavailable;

        $this->browser->signIn();
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertNull($this->user()->passwordCheckedAt());
    }

    public function testABreachedPasswordIsChangedBeforeAnyPageAndThenThePageFirstAskedForOpens(): void
    {
        $this->answer = BreachCheck::Breached;

        $this->client->request('GET', '/account/profile');
        $this->browser->signIn();
        self::assertResponseRedirects('http://localhost/account/profile');
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/password/breached');
        $this->client->request('GET', '/settings/people');
        self::assertResponseRedirects('/account/password/breached');

        $crawler = $this->client->request('GET', '/account/password/breached');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-password-breached]', 'appears in a known data breach');
        self::assertSame('new-password', $crawler->filter('#new-password')->attr('autocomplete'));
        self::assertCount(0, $crawler->filter('#current-password'));
        self::assertSame(IdentityFixtures::EMAIL, $crawler->filter('input[autocomplete="username"]')->attr('value'));
        self::assertCount(1, $crawler->filter('form[action="/logout"]'));

        // The breached password itself, even with the list down, and a short one are refused.
        $this->answer = BreachCheck::Unavailable;
        $this->replace(IdentityFixtures::PASSWORD);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#password-breached-form', 'appears in a known data breach');
        $this->replace('too-short');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#password-breached-form', 'A password has at least 15 characters.');
        self::assertTrue(password_verify(IdentityFixtures::PASSWORD, (string) $this->user()->passwordHash()));

        $this->replace(self::NEW_PASSWORD);
        self::assertResponseRedirects('/account/profile');
        $mails = $this->mails();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Your password is changed.');
        self::assertTrue(password_verify(self::NEW_PASSWORD, (string) $this->user()->passwordHash()));
        self::assertSame(['Your Foresi password was changed'], array_map(static fn (SystemMail $mail): string => $mail->subject, $mails));
        $this->client->request('GET', '/settings/people');
        self::assertResponseIsSuccessful();
    }

    public function testSigningOutAndInAgainAsksAgain(): void
    {
        $this->answer = BreachCheck::Breached;
        $this->browser->signIn();
        $this->client->getCookieJar()->clear();

        $this->browser->signIn();
        $this->client->followRedirect();

        self::assertResponseRedirects('/account/password/breached');
        self::assertCount(2, $this->asked());
    }

    public function testAForgedFormChangesNothing(): void
    {
        $this->answer = BreachCheck::Breached;
        $this->browser->signIn();

        $this->client->request('POST', '/account/password/breached', ['_token' => 'forged', 'newPassword' => self::NEW_PASSWORD]);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue(password_verify(IdentityFixtures::PASSWORD, (string) $this->user()->passwordHash()));
    }

    /**
     * The passwords looked up so far; read through a method, since the fake adds to them.
     *
     * @return list<string>
     */
    private function asked(): array
    {
        return $this->asked;
    }

    /** @internal for the fake above */
    public function answer(string $password): BreachCheck
    {
        $this->asked[] = $password;

        return $this->answer;
    }

    private function replace(string $password): void
    {
        $crawler = $this->client->request('GET', '/account/password/breached');
        $this->client->submit($crawler->filter('#password-breached-form')->form(['newPassword' => $password]));
    }

    private function user(): User
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        return self::getContainer()->get(UserRepository::class)->findByEmail(IdentityFixtures::EMAIL) ?? throw new \LogicException('The fixture user is missing.');
    }

    /**
     * @return list<SystemMail>
     */
    private function mails(): array
    {
        $transport = self::getContainer()->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(array_map(static fn (\Symfony\Component\Messenger\Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof SystemMail));
    }
}

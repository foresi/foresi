<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Ui\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Work\Domain\EmailDelivery;
use Foresi\Work\Domain\NotificationKind;
use Foresi\Work\Domain\NotificationPreference;
use Foresi\Work\Infrastructure\Mail\NotificationLinks;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The signed link at the foot of a notification e-mail, opened without
 * signing in.
 */
final class UnsubscribeControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        $this->browser->seed(role: Role::Member);
    }

    public function testOpeningTheLinkAsksFirstAndChangesNothing(): void
    {
        $link = $this->link('mentioned');

        $crawler = $this->client->request('GET', $link);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Stop e-mails');
        self::assertSame('Stop e-mails about mentions in comments?', trim($crawler->filter('[data-unsubscribe-question]')->text()));
        self::assertSame($link, $crawler->filter('form')->attr('action'));
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertNull($this->preference());
    }

    public function testTheButtonStopsThatKindOfEMailOnly(): void
    {
        $crawler = $this->client->request('GET', $this->link('mentioned'));

        $crawler = $this->client->submit($crawler->filter('form')->form());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'E-mails stopped');
        self::assertSame('No more e-mails about mentions.', trim($crawler->filter('[data-unsubscribe-done]')->text()));
        $preference = $this->preference();
        self::assertInstanceOf(NotificationPreference::class, $preference);
        self::assertSame(EmailDelivery::Off, $preference->delivery(NotificationKind::Mentioned));
        self::assertSame(EmailDelivery::Immediate, $preference->delivery(NotificationKind::Assigned));
        self::assertSame(EmailDelivery::Digest, $preference->delivery(NotificationKind::Commented));
    }

    public function testAMailClientUnsubscribesInOneClickWithoutASession(): void
    {
        $this->client->request('POST', $this->link('digest'), ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseIsSuccessful();
        $preference = $this->preference();
        self::assertInstanceOf(NotificationPreference::class, $preference);
        self::assertSame(EmailDelivery::Immediate, $preference->delivery(NotificationKind::Mentioned));
        self::assertSame(EmailDelivery::Off, $preference->delivery(NotificationKind::Commented));
        self::assertSame(EmailDelivery::Off, $preference->delivery(NotificationKind::Shared));

        // Twice is the same.
        $this->client->request('POST', $this->link('digest'));
        self::assertResponseIsSuccessful();
    }

    public function testASignedInPersonOfTheOrganisationKeepsTheirSession(): void
    {
        $this->browser->signIn();

        $this->client->request('POST', $this->link('assigned'));

        self::assertResponseIsSuccessful();
        self::assertSame(EmailDelivery::Off, $this->preference()?->delivery(NotificationKind::Assigned));
        $this->client->request('GET', '/account/notifications');
        self::assertResponseIsSuccessful();
    }

    public function testThePageIsInTheLanguageOfThePerson(): void
    {
        $this->em->getRepository(Membership::class)->findOneBy([])?->user()->changeLocale('cs');
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->link('assigned'));

        self::assertSelectorTextContains('h1', 'Vypnout e-maily');
        self::assertSame('Vypnout e-maily o úkolech, které vám někdo přiřadí?', trim($crawler->filter('[data-unsubscribe-question]')->text()));
        self::assertSame('cs', $crawler->filter('html')->attr('lang'));
        $crawler = $this->client->submit($crawler->filter('form')->form());
        self::assertSame('E-maily o přiřazených úkolech už nepřijdou.', trim($crawler->filter('[data-unsubscribe-done]')->text()));
    }

    public function testAChangedLinkIsNotFound(): void
    {
        $link = $this->link('mentioned');

        foreach ([
            str_replace('/mentioned?', '/assigned?', $link),
            str_replace('lang=en', 'lang=cs', $link),
            preg_replace('/_hash=.{4}/', '_hash=AAAA', $link),
            strstr($link, '?', true),
            $link.'&extra=1',
        ] as $changed) {
            $this->client->request('GET', (string) $changed);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('POST', (string) $changed);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertNull($this->preference());
    }

    public function testALinkSentWithTheOrganisationInThePathStillWorks(): void
    {
        $signer = self::getContainer()->get('uri_signer');
        $link = $signer->sign('http://localhost/unsubscribe/0190a0a0-0000-7000-8000-0000000000aa/'.$this->membership()->id().'/mentioned?lang=en');

        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertNull($this->preference());
        $this->client->request('POST', $link);
        self::assertResponseIsSuccessful();
        self::assertSame(EmailDelivery::Off, $this->preference()?->delivery(NotificationKind::Mentioned));

        $this->client->request('POST', str_replace('0000000000aa', '0000000000bb', $link));
        self::assertResponseStatusCodeSame(404);
    }

    public function testASignedLinkOfNothingKnownIsNotFound(): void
    {
        $signer = self::getContainer()->get('uri_signer');
        $base = 'http://localhost/unsubscribe/';

        $this->client->request('GET', $signer->sign($base.$this->membership()->id().'/everything'));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $signer->sign($base.$this->membership()->id().'/everything'));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $signer->sign($base.'0190a0a0-0000-7000-8000-000000000000/mentioned'));
        self::assertResponseStatusCodeSame(404);
    }

    private function link(string $what): string
    {
        return self::getContainer()->get(NotificationLinks::class)->unsubscribe($this->membership(), $what) ?? self::fail('The instance has screens.');
    }

    private function membership(): Membership
    {
        $membership = $this->em->getRepository(Membership::class)->findOneBy([]);
        self::assertInstanceOf(Membership::class, $membership);

        return $membership;
    }

    private function preference(): ?NotificationPreference
    {
        $this->em->clear();

        return $this->em->getRepository(NotificationPreference::class)->findOneBy([]);
    }
}

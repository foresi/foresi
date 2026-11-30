<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui;

use Foresi\Identity\Domain\User;
use Foresi\Shared\Infrastructure\Language\InstalledLanguages;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The languages come from the installed modules (ADR 0052): a language pack puts
 * its language into the menu, and when the pack is gone, those who chose it are
 * served in the language of the instance.
 */
final class LanguagePackSwitchTest extends WebTestCase
{
    private KernelBrowser $client;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    public function testALanguageOfAPackIsInTheMenuAndCanBeChosen(): void
    {
        // Set before anything reads the languages, the way a module's source would add it.
        self::getContainer()->set(InstalledLanguages::class, new InstalledLanguages(['en' => 'English', 'cs' => 'Čeština', 'de' => 'Deutsch'], 'cs'));
        $this->browser->seed('en');
        $this->browser->signIn();

        $crawler = $this->client->request('GET', '/');
        $buttons = $crawler->filter('form[action="/account/language"] button[name="locale"]');
        self::assertSame(['en', 'cs', 'de'], $buttons->each(static fn ($button): ?string => $button->attr('value')));
        self::assertSame('Deutsch', trim($buttons->filter('[value="de"]')->text()));

        $this->client->submit($crawler->filter('form[action="/account/language"] button[value="de"]')->form());

        self::assertResponseRedirects('/');
        self::assertSame('de', $this->storedLocale());
        $this->client->followRedirect();
        self::assertSame('de', $this->client->getRequest()->getLocale());
        self::assertSame('de', $this->client->getCrawler()->filter('html')->attr('lang'));
        // The pack has no texts here, so they are in English.
        self::assertSelectorTextContains('main h1', 'Dashboard');
        self::assertSame(['false', 'false', 'true'], $this->client->getCrawler()->filter('form[action="/account/language"] button[name="locale"]')->each(static fn ($button): ?string => $button->attr('aria-checked')));
    }

    public function testSomeoneWhoseLanguageIsNoLongerOfferedIsServedInTheLanguageOfTheInstance(): void
    {
        $this->browser->seed('de');
        $this->browser->signIn();

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        // The tests run in Czech (config/packages/test/foresi.yaml).
        self::assertSame('cs', $this->client->getRequest()->getLocale());
        self::assertSame('cs', $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextContains('main h1', 'Přehled');
        $buttons = $crawler->filter('form[action="/account/language"] button[name="locale"]');
        self::assertSame(['en', 'cs'], $buttons->each(static fn ($button): ?string => $button->attr('value')));
        self::assertSame(['false', 'true'], $buttons->each(static fn ($button): ?string => $button->attr('aria-checked')));
        // Nothing is rewritten: the choice is kept for when the pack is back.
        self::assertSame('de', $this->storedLocale());
    }

    private function storedLocale(): string
    {
        $em = $this->browser->em();
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['email' => IdentityFixtures::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user->locale();
    }
}

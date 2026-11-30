<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Language;

use Foresi\Kernel;
use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Contract\Language\Languages;
use Foresi\Shared\Infrastructure\Language\LanguagesPass;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The languages of the installed modules in a booted application (ADR 0052).
 */
final class LanguagesKernelTest extends WebTestCase
{
    public function testTheInstalledLanguagesAreEnglishAndCzechAndTheTestsDefaultIsCzech(): void
    {
        $container = self::getContainer();
        $languages = $container->get(Languages::class);

        self::assertSame(['en', 'cs'], array_column($languages->all(), 'code'));
        self::assertEquals([new Language('en', 'English'), new Language('cs', 'Čeština')], $languages->all());
        // config/packages/test/foresi.yaml
        self::assertSame('cs', $languages->default()->code);
        self::assertSame('cs', $container->getParameter(LanguagesPass::DEFAULT));
        self::assertSame('cs', $container->getParameter('kernel.default_locale'));
    }

    public function testSymfonyKnowsTheSameLanguages(): void
    {
        $container = self::getContainer();
        $translator = $container->get(TranslatorInterface::class);

        self::assertSame(['en', 'cs'], $container->getParameter('kernel.enabled_locales'));
        self::assertSame(['en'], $translator->getFallbackLocales());
    }

    public function testWithoutConfigurationTheInstanceIsInEnglish(): void
    {
        $kernel = new Kernel('prod', false);
        $kernel->boot();

        try {
            $container = $kernel->getContainer();
            self::assertSame('en', $container->getParameter(LanguagesPass::DEFAULT));
            self::assertSame('en', $container->getParameter('kernel.default_locale'));
            self::assertSame(['en', 'cs'], $container->getParameter('kernel.enabled_locales'));
            self::assertSame('en', $container->get(Languages::class)->default()->code);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testTheLoginPageFollowsTheLanguageOfTheInstance(): void
    {
        $client = self::createClient();

        $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        // config/packages/test/foresi.yaml; the prod kernel above has no such file and is in English.
        self::assertSame('cs', $client->getCrawler()->filter('html')->attr('lang'));
    }

    public function testEveryModuleWithTranslationsHasTheEnglishCatalogue(): void
    {
        $checked = 0;
        foreach (new InstalledModules(\dirname(__DIR__, 4))->graph()->all() as $module) {
            $directory = InstalledModules::directoryOf($module).'/translations';
            if (!is_dir($directory)) {
                continue;
            }
            ++$checked;
            self::assertNotSame([], glob($directory.'/messages*.en.yaml'), \sprintf('%s has translations but no English catalogue, the language every text falls back to.', $module->package));
        }

        self::assertGreaterThan(0, $checked);
    }
}

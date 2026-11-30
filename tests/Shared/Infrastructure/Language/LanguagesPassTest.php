<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Language;

use Foresi\Shared\Contract\Language\Languages;
use Foresi\Shared\Contract\Language\LanguageSource;
use Foresi\Shared\Infrastructure\Language\InstalledLanguages;
use Foresi\Shared\Infrastructure\Language\LanguagesPass;
use Foresi\Shared\Infrastructure\Language\SharedLanguages;
use Foresi\Tests\Shared\Fixtures\Language\GermanPack;
use Foresi\Tests\Shared\Fixtures\Language\NotAPack;
use Foresi\Tests\Shared\Fixtures\Language\OtherGermanPack;
use Foresi\Tests\Shared\Fixtures\Language\PackWithArgument;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The languages of the installed modules are collected when the container is
 * built (ADR 0052), because Symfony copies the list while it loads.
 */
final class LanguagesPassTest extends TestCase
{
    public function testSharedsLanguagesComeFirstEvenWhenAnotherSourceWasRegisteredEarlier(): void
    {
        $container = $this->container('en', GermanPack::class, SharedLanguages::class);

        new LanguagesPass()->process($container);

        self::assertSame(['en', 'cs', 'de'], $this->codes($container));
    }

    public function testALanguagePackAddsItsLanguage(): void
    {
        $container = $this->container('cs', SharedLanguages::class, GermanPack::class);

        new LanguagesPass()->process($container);

        $definition = $container->getDefinition(InstalledLanguages::class);
        self::assertSame(['en' => 'English', 'cs' => 'Čeština', 'de' => 'Deutsch'], $definition->getArgument(0));
        self::assertSame('cs', $definition->getArgument(1));
    }

    public function testACodeTwoSourcesOfferIsRefusedNamingBoth(): void
    {
        $container = $this->container('en', SharedLanguages::class, GermanPack::class, OtherGermanPack::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The language "de" is contributed by both %s and %s.', GermanPack::class, OtherGermanPack::class));

        new LanguagesPass()->process($container);
    }

    public function testADefaultNoModuleOffersIsRefused(): void
    {
        $container = $this->container('de', SharedLanguages::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('The parameter foresi.default_language is "de", which no installed module offers; the languages are: en, cs.');

        new LanguagesPass()->process($container);
    }

    public function testTheDefaultCannotBeAnEnvironmentVariable(): void
    {
        $container = $this->container('%env(FORESI_LANGUAGE)%', SharedLanguages::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('cannot be an environment variable');

        new LanguagesPass()->process($container);
    }

    public function testASourceWithARequiredArgumentIsRefused(): void
    {
        $container = $this->container('en', SharedLanguages::class, PackWithArgument::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains(PackWithArgument::class.' is created when the container is built, so its constructor takes no required argument.');

        new LanguagesPass()->process($container);
    }

    public function testATaggedServiceThatIsNoSourceIsRefused(): void
    {
        $container = $this->container('en', SharedLanguages::class, NotAPack::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The service %s is tagged %s but is no %s.', NotAPack::class, LanguageSource::TAG, LanguageSource::class));

        new LanguagesPass()->process($container);
    }

    public function testAContainerWithoutTheDefaultParameterIsLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->register(SharedLanguages::class)->addTag(LanguageSource::TAG);

        new LanguagesPass()->process($container);

        self::assertFalse($container->hasDefinition(InstalledLanguages::class));
        self::assertFalse($container->hasAlias(Languages::class));
        self::assertArrayNotHasKey('kernel.enabled_locales', $container->getParameterBag()->all());
    }

    public function testAContainerWithoutTranslatorAndRouterOnlyGetsTheServiceAndTheParameter(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(LanguagesPass::DEFAULT, 'en');
        $container->register(SharedLanguages::class)->addTag(LanguageSource::TAG);

        new LanguagesPass()->process($container);

        self::assertSame(['en', 'cs'], $container->getParameter('kernel.enabled_locales'));
        self::assertTrue($container->hasDefinition(InstalledLanguages::class));
    }

    public function testTheTranslatorAndTheRouterGetTheLanguages(): void
    {
        $container = $this->container('en', SharedLanguages::class, GermanPack::class);

        new LanguagesPass()->process($container);

        self::assertSame(['en', 'cs', 'de'], $container->getDefinition('translator.default')->getArgument(5));
        self::assertSame(['_locale' => 'en|cs|de'], $container->getDefinition('routing.loader')->getArgument(2));
        self::assertSame(['en', 'cs', 'de'], $container->getParameter('kernel.enabled_locales'));
    }

    public function testTheLanguagesAreAPublicServiceAndAnAlias(): void
    {
        $container = $this->container('en', SharedLanguages::class);

        new LanguagesPass()->process($container);

        self::assertTrue($container->getDefinition(InstalledLanguages::class)->isPublic());
        self::assertTrue($container->getAlias(Languages::class)->isPublic());
        self::assertSame(InstalledLanguages::class, (string) $container->getAlias(Languages::class));
    }

    /**
     * @param class-string<object> ...$sources in the order they are registered
     */
    private function container(string $default, string ...$sources): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(LanguagesPass::DEFAULT, $default);
        foreach ($sources as $source) {
            $definition = $container->register($source);
            $definition->addTag(LanguageSource::TAG);
        }
        $container->register('translator.default')->setArguments([null, null, [], [], false, [], []]);
        $container->register('routing.loader')->setArguments([null, null, ['_locale' => 'cs|en']]);

        return $container;
    }

    /**
     * @return list<array-key>
     */
    private function codes(ContainerBuilder $container): array
    {
        $names = $container->getDefinition(InstalledLanguages::class)->getArgument(0);
        self::assertIsArray($names);

        return array_keys($names);
    }
}

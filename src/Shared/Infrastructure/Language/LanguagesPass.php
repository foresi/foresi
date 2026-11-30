<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Language;

use Foresi\Shared\Contract\Language\Languages;
use Foresi\Shared\Contract\Language\LanguageSource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Collects the languages of the installed modules (ADR 0052) and gives them to
 * Symfony, which needs the list when the container is built: the translator and
 * the router copy "enabled_locales" while they load, everything else reads the
 * parameter.
 */
final class LanguagesPass implements CompilerPassInterface
{
    public const string DEFAULT = 'foresi.default_language';

    public function process(ContainerBuilder $container): void
    {
        $parameters = $container->getParameterBag()->all();
        if (!isset($parameters[self::DEFAULT])) {
            return;
        }
        $names = $this->names($container);
        $default = $parameters[self::DEFAULT];
        if (!\is_string($default) || !isset($names[$default])) {
            throw new \LogicException(\sprintf('The parameter %s is %s, which no installed module offers; the languages are: %s. The container is built with it, so it cannot be an environment variable.', self::DEFAULT, json_encode($default, \JSON_THROW_ON_ERROR), implode(', ', array_keys($names))));
        }

        $container->register(InstalledLanguages::class, InstalledLanguages::class)->setArguments([$names, $default])->setPublic(true);
        $container->setAlias(Languages::class, InstalledLanguages::class)->setPublic(true);

        $codes = array_keys($names);
        $container->setParameter('kernel.enabled_locales', $codes);
        if ($container->hasDefinition('translator.default')) {
            $container->getDefinition('translator.default')->setArgument(5, $codes);
        }
        if ($container->hasDefinition('routing.loader')) {
            $container->getDefinition('routing.loader')->replaceArgument(2, ['_locale' => implode('|', $codes)]);
        }
    }

    /**
     * @return array<string, string> the native name by code, Shared's first
     */
    private function names(ContainerBuilder $container): array
    {
        $names = [];
        $sources = [];
        foreach ($this->sources($container) as $class => $source) {
            foreach ($source->languages() as $language) {
                if (isset($sources[$language->code])) {
                    throw new \LogicException(\sprintf('The language "%s" is contributed by both %s and %s.', $language->code, $sources[$language->code], $class));
                }
                $sources[$language->code] = $class;
                $names[$language->code] = $language->nativeName;
            }
        }

        return $names;
    }

    /**
     * @return array<class-string<LanguageSource>, LanguageSource>
     */
    private function sources(ContainerBuilder $container): array
    {
        $sources = [];
        foreach (array_keys($container->findTaggedServiceIds(LanguageSource::TAG)) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass() ?? $id);
            $reflection = \is_string($class) ? $container->getReflectionClass($class, false) : null;
            if (!$reflection instanceof \ReflectionClass || !$reflection->implementsInterface(LanguageSource::class)) {
                throw new \LogicException(\sprintf('The service %s is tagged %s but is no %s.', $id, LanguageSource::TAG, LanguageSource::class));
            }
            if (0 < ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0)) {
                throw new \LogicException(\sprintf('%s is created when the container is built, so its constructor takes no required argument.', $reflection->getName()));
            }
            $source = $reflection->newInstance();
            \assert($source instanceof LanguageSource);
            $sources[$source::class] = $source;
        }
        $shared = isset($sources[SharedLanguages::class]) ? [SharedLanguages::class => $sources[SharedLanguages::class]] : [];

        return $shared + $sources;
    }
}

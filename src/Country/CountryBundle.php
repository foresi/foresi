<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country;

use Foresi\Country\Domain\PeppolScheme;
use Foresi\Shared\Infrastructure\Module\ModuleBundle;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Country-specific rules, registers and formats. Its settings are the bundle's
 * configuration, foresi_country in config/packages/foresi_country.yaml of the application; without
 * them, the firm's Peppol address is its VAT number:
 *
 *     foresi_country:
 *         peppol:
 *             seller:
 *                 scheme: '0088'
 *                 id: '1548079098355'
 */
final class CountryBundle extends ModuleBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('peppol')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('seller')
                            ->info('The Peppol electronic address of the firm. Left out, it is the VAT number of the firm in the scheme of its country\'s VAT numbers.')
                            ->addDefaultsIfNotSet()
                            ->validate()
                                ->ifTrue(static fn (array $seller): bool => \in_array($seller['scheme'], [null, ''], true) !== \in_array($seller['id'], [null, ''], true))
                                ->thenInvalid('A Peppol address needs both its scheme and its id.')
                            ->end()
                            ->children()
                                ->scalarNode('scheme')
                                    ->info('A code of the Peppol participant identifier schemes, quoted, such as \'9929\'.')
                                    ->defaultNull()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $scheme): bool => null !== $scheme && '' !== $scheme && (!\is_string($scheme) || !PeppolScheme::isKnown($scheme)))
                                        ->thenInvalid('%s is no Peppol scheme; write its code in quotes, such as \'9929\'.')
                                    ->end()
                                ->end()
                                ->scalarNode('id')
                                    ->info('The identifier in that scheme, quoted, such as \'CZ12345679\'.')
                                    ->defaultNull()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $id): bool => null !== $id && !\is_string($id))
                                        ->thenInvalid('A Peppol id is a text; write it in quotes.')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        /** @var array{peppol: array{seller: array{scheme: string|null, id: string|null}}} $config */
        $seller = $config['peppol']['seller'];
        $container->parameters()->set('country.peppol_seller_scheme', $seller['scheme'] ?? '');
        $container->parameters()->set('country.peppol_seller_id', $seller['id'] ?? '');
    }
}

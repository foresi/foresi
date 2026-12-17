<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy;

use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Shared\Infrastructure\Module\ModuleBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * The requests of the people the firm keeps data about (ADR 0058): access,
 * portability and erasure, answered from every module at once.
 */
final class PrivacyBundle extends ModuleBundle
{
    protected function messageRouting(): array
    {
        return [
            // The export of a request is generated after the request asked for it was stored.
            GenerateExport::class => 'async',
        ];
    }

    protected function prepend(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ('test' === $container->env()) {
            // The records only the tests of this module map, which the fixture source keeps.
            $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['PrivacyFixtures' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => '%kernel.project_dir%/tests/Privacy/Fixtures',
                'prefix' => 'Foresi\\Tests\\Privacy\\Fixtures',
                'alias' => 'PrivacyFixtures',
            ]]]]);
        }
    }
}

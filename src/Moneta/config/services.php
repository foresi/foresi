<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Infrastructure\Doctrine\DoctrineMonetaAccounts;
use Foresi\Moneta\Infrastructure\Doctrine\DoctrineMonetaConnections;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * The services of the Moneta module, loaded by Foresi\Moneta\MonetaBundle.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Foresi\\Moneta\\', '../')
        ->exclude(['../config/', '../migrations/', '../MonetaBundle.php']);

    $services->alias(MonetaConnections::class, DoctrineMonetaConnections::class);
    $services->alias(MonetaAccounts::class, DoctrineMonetaAccounts::class);

    if ('test' === $container->env()) {
        $services->alias(MonetaConnections::class, DoctrineMonetaConnections::class)->public();
        $services->alias(MonetaAccounts::class, DoctrineMonetaAccounts::class)->public();
    }
};

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Deals\Application\View\DealQueries;
use Foresi\Deals\Infrastructure\Doctrine\DoctrineDealQueries;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * The services of the Sales module, loaded by Foresi\Deals\DealsBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\Deals\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../DealsBundle.php', '../Domain/']);
    if ('test' === $container->env()) {
        // Only the screens use it, so without Ui the container drops it; the tests use it directly.
        $services->alias(DealQueries::class, DoctrineDealQueries::class)->public();
    }
};

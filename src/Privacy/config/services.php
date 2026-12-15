<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Infrastructure\Doctrine\DoctrineRecordValues;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * The services of the Privacy module, loaded by Foresi\Privacy\PrivacyBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Foresi\\Privacy\\', '../')
        ->exclude(['../config/', '../migrations/', '../templates/', '../translations/', '../Integration/', '../PrivacyBundle.php']);

    // The contract services the sources of other modules call from their Integration/Privacy/.
    $services->alias(RecordValues::class, DoctrineRecordValues::class)->public();
};

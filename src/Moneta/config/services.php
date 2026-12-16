<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaClient;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Application\WarningMails;
use Foresi\Moneta\Infrastructure\Doctrine\DoctrineMonetaAccounts;
use Foresi\Moneta\Infrastructure\Doctrine\DoctrineMonetaConnections;
use Foresi\Moneta\Infrastructure\Http\HttpMonetaClient;
use Foresi\Moneta\Infrastructure\Mail\MonetaWarningMailer;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/*
 * The services of the Moneta module, loaded by Foresi\Moneta\MonetaBundle.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Foresi\\Moneta\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../MonetaBundle.php']);

    $services->alias(MonetaConnections::class, DoctrineMonetaConnections::class);
    $services->alias(MonetaAccounts::class, DoctrineMonetaAccounts::class);
    $services->alias(WarningMails::class, MonetaWarningMailer::class);

    // The API of MONETA: no redirects, short waits, and the name of this application, which MONETA asks for.
    $services->set('moneta.client', HttpClientInterface::class)
        ->factory(HttpClient::createForBaseUri(...))
        ->args(['https://api.moneta.cz', [
            'headers' => ['Accept' => 'application/json', 'application_name' => 'Foresi'],
            'max_redirects' => 0,
            'timeout' => 10,
            'max_duration' => 30,
        ]]);
    $services->alias(MonetaClient::class, HttpMonetaClient::class);

    if ('test' === $container->env()) {
        // A test puts a bank of its own in its place; nothing in a test reaches MONETA.
        $services->get(HttpMonetaClient::class)->public();
        $services->alias(MonetaConnections::class, DoctrineMonetaConnections::class)->public();
        $services->alias(MonetaAccounts::class, DoctrineMonetaAccounts::class)->public();
    }
};

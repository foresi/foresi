<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Calendar\Application\CalendarFeedReader;
use Foresi\Calendar\Contract\CalendarEntrySource;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * The services of the Calendar module, loaded by Foresi\Calendar\CalendarBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\Calendar\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../CalendarBundle.php']);

    // Modules that plan things in time plug in through Foresi\Calendar\Contract\CalendarEntrySource.
    $services->set(CalendarFeedReader::class)
        ->arg('$sources', tagged_iterator(CalendarEntrySource::TAG));

    // Declared here (private) so PHPStan, which reads the dev container, knows the ids
    // the tests use; public in the test env below.
    $services->alias('test.calendar_feed_limiter', 'limiter.calendar_feed');

    if ('test' === $container->env()) {
        // The budgets of the rate limiters, in memory; a test may spend one.
        $services->set('test.calendar_feed_storage', InMemoryStorage::class);
        $services->alias('test.calendar_feed_limiter', 'limiter.calendar_feed')->public();
    }
};

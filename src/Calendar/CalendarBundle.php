<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Calendar;

use Foresi\Shared\Infrastructure\Module\ModuleBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Personal iCal feed addresses that any module can fill with calendar entries.
 */
final class CalendarBundle extends ModuleBundle
{
    protected function prepend(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', ['rate_limiter' => $this->rateLimiters($container->env())]);
    }

    /**
     * The budget of a calendar feed address.
     * A test keeps them in memory, so they never leak between test runs.
     *
     * @return array<string, array{policy: string, limit: int, interval: string, storage_service?: string}>
     */
    private function rateLimiters(?string $environment): array
    {
        $limiters = [
            // Fetches per feed token (CalendarFeedController). Calendar apps fetch every few hours, so
            // 30 an hour leaves room for a person pressing refresh.
            'calendar_feed' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '1 hour'],
        ];
        if ('test' === $environment) {
            foreach (array_keys($limiters) as $name) {
                $limiters[$name]['storage_service'] = 'test.'.$name.'_storage';
            }
        }

        return $limiters;
    }
}

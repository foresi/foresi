<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Mail;

use Foresi\Shared\Infrastructure\Module\ModuleBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Inbound mail: the operator mailbox and the webhook it comes in by, the
 * check of who sent it, and the files it is kept in.
 */
final class MailBundle extends ModuleBundle
{
    protected function prepend(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', ['rate_limiter' => $this->rateLimiters($container->env())]);
    }

    /**
     * The budgets of the inbound mail webhook, per client address.
     * A test keeps them in memory, so they never leak between test runs.
     *
     * @return array<string, array{policy: string, limit: int, interval: string, storage_service?: string}>
     */
    private function rateLimiters(?string $environment): array
    {
        $limiters = [
            // Requests whose secret is wrong or missing.
            'inbound_mail' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute'],
            // Requests with the right secret, a budget of their own, so strangers sharing the relay's
            // address cannot lock it out.
            'inbound_mail_relay' => ['policy' => 'sliding_window', 'limit' => 600, 'interval' => '1 minute'],
        ];
        if ('test' === $environment) {
            foreach (array_keys($limiters) as $name) {
                $limiters[$name]['storage_service'] = 'test.'.$name.'_storage';
            }
        }

        return $limiters;
    }
}

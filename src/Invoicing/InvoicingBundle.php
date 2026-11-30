<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing;

use Foresi\Invoicing\Application\DeliverInvoiceSend;
use Foresi\Invoicing\Application\IssueRecurringTemplate;
use Foresi\Invoicing\Infrastructure\Messenger\WaitForLeaseMiddleware;
use Foresi\Shared\Infrastructure\Module\ModuleBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Issued invoices, credit notes and recurring templates, their payments and
 * their delivery by e-mail.
 */
final class InvoicingBundle extends ModuleBundle
{
    protected function messageRouting(): array
    {
        return [
            // A recurring template saved or resumed after the day's run, issued at once.
            IssueRecurringTemplate::class => 'async',
            // Sending documents by e-mail, on its own queue.
            DeliverInvoiceSend::class => 'mail',
        ];
    }

    protected function prepend(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', ['messenger' => ['buses' => ['messenger.bus.default' => ['middleware' => [
            // A delivery waiting for another worker's lease is put back, not retried.
            WaitForLeaseMiddleware::class,
        ]]]]]);
        $builder->prependExtensionConfig('framework', ['rate_limiter' => $this->rateLimiters($container->env())]);
    }

    /**
     * The budgets of the e-mail this module sends and of the links in it.
     * A test keeps them in memory, so they never leak between test runs.
     *
     * @return array<string, array{policy: string, limit: int, interval: string, storage_service?: string}>
     */
    private function rateLimiters(?string $environment): array
    {
        $limiters = [
            // Test e-mails of the firm's mail server, per signed-in user.
            'mail_test' => ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '1 minute'],
            // Documents sent by e-mail, per signed-in user and for the whole firm.
            'invoice_send' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '1 minute'],
            'invoice_send_firm' => ['policy' => 'sliding_window', 'limit' => 500, 'interval' => '1 day'],
            // Public links to sent documents, per client address.
            'document_link' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 minute'],
        ];
        if ('test' === $environment) {
            foreach (array_keys($limiters) as $name) {
                $limiters[$name]['storage_service'] = 'test.'.$name.'_storage';
            }
        }

        return $limiters;
    }
}

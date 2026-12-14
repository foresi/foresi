<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Security;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Gives the check against known breaches (packages/validator.yaml) a short
 * timeout. Symfony asks the list with the shared HTTP client, which waits as
 * long as PHP lets it: a list that hangs would hold the sign-in for a minute.
 * With the timeout the call fails fast, the check counts as unavailable, the
 * password is let through and the check runs again at the next sign-in.
 */
final class BreachCheckTimeoutPass implements CompilerPassInterface
{
    public const string VALIDATOR = 'validator.not_compromised_password';
    /** Seconds without a byte from the list. */
    public const float IDLE_TIMEOUT = 2.0;
    /** Seconds the whole answer may take. */
    public const float MAX_DURATION = 3.0;

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::VALIDATOR) || !$container->hasDefinition('http_client') && !$container->hasAlias('http_client')) {
            return;
        }

        $client = new Definition(HttpClientInterface::class)
            ->setFactory([new Reference('http_client'), 'withOptions'])
            ->setArguments([['timeout' => self::IDLE_TIMEOUT, 'max_duration' => self::MAX_DURATION]]);
        $container->getDefinition(self::VALIDATOR)->replaceArgument(0, $client);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives Symfony's breach check (validator.not_compromised_password, defined by
 * FrameworkBundle with the shared http_client) the client with a short timeout
 * (Foresi\Identity\Infrastructure\Security\BreachListClient).
 */
final class BreachListClientPass implements CompilerPassInterface
{
    public const string CLIENT = 'identity.breach_list_http_client';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('validator.not_compromised_password')) {
            return;
        }

        $container->getDefinition('validator.not_compromised_password')->setArgument(0, new Reference(self::CLIENT));
    }
}

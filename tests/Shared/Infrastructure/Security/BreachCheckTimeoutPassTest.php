<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Security;

use Foresi\Shared\Infrastructure\Security\BreachCheckTimeoutPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;

/**
 * The check against known breaches asks the list with a client that gives up
 * after a few seconds, so a list that hangs never holds the sign-in.
 */
final class BreachCheckTimeoutPassTest extends TestCase
{
    public function testTheValidatorAsksWithAClientThatHasAShortTimeout(): void
    {
        $container = new ContainerBuilder();
        $container->register('http_client', MockHttpClient::class);
        $container->register(BreachCheckTimeoutPass::VALIDATOR, NotCompromisedPasswordValidator::class)
            ->setArguments([new Reference('http_client'), 'UTF-8', true, null]);

        new BreachCheckTimeoutPass()->process($container);

        $client = $container->getDefinition(BreachCheckTimeoutPass::VALIDATOR)->getArgument(0);
        self::assertInstanceOf(Definition::class, $client);
        self::assertSame('http_client', (string) $client->getFactory()[0]);
        self::assertSame('withOptions', $client->getFactory()[1]);
        self::assertSame([['timeout' => 2.0, 'max_duration' => 3.0]], $client->getArguments());
        self::assertSame(['UTF-8', true, null], \array_slice($container->getDefinition(BreachCheckTimeoutPass::VALIDATOR)->getArguments(), 1));
    }

    public function testAnInstallationWithoutAnHttpClientIsLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->register(BreachCheckTimeoutPass::VALIDATOR, NotCompromisedPasswordValidator::class)
            ->setArguments([null, 'UTF-8', false]);

        new BreachCheckTimeoutPass()->process($container);

        self::assertNull($container->getDefinition(BreachCheckTimeoutPass::VALIDATOR)->getArgument(0));
    }
}

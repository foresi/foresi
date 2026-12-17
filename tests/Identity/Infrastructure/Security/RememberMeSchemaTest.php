<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\ToolEvents;
use Symfony\Bridge\Doctrine\SchemaListener\RememberMeTokenProviderDoctrineSchemaListener;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The "keep me signed in" cookie is signed and keeps no table, so Doctrine's schema listener for
 * remember-me tokens is left out (IdentityBundle::build): it would build the remember-me handler,
 * and with it need APP_SECRET, on every schema command.
 */
final class RememberMeSchemaTest extends KernelTestCase
{
    public function testTheSchemaHasNoListenerForRememberMeTokens(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $listeners = $entityManager->getEventManager()->getListeners(ToolEvents::postGenerateSchema);

        self::assertSame([], array_values(array_filter($listeners, static fn (object $listener): bool => $listener instanceof RememberMeTokenProviderDoctrineSchemaListener)));
    }
}

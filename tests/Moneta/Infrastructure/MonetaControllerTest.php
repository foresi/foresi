<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Infrastructure;

use Foresi\Moneta\Infrastructure\Http\MonetaController;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The MONETA page is routed under Settings; what it shows is another task's.
 */
final class MonetaControllerTest extends KernelTestCase
{
    public function testTheRouteIsUnderSettings(): void
    {
        self::bootKernel();

        $route = self::getContainer()->get(RouterInterface::class)->getRouteCollection()->get(MonetaController::ROUTE);

        self::assertNotNull($route);
        self::assertSame('/settings/moneta', $route->getPath());
        self::assertSame(['GET'], $route->getMethods());
    }
}

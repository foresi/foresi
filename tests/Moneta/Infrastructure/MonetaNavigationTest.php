<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Infrastructure;

use Foresi\Identity\Domain\Role;
use Foresi\Moneta\Infrastructure\Controller\MonetaController;
use Foresi\Moneta\Infrastructure\Navigation\MonetaNavigation;
use Foresi\Tests\Moneta\Support\MonetaTestCase;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;

/**
 * MONETA is in Settings, among the connections, for the owners only.
 */
final class MonetaNavigationTest extends MonetaTestCase
{
    public function testAnOwnerHasMonetaAmongTheConnections(): void
    {
        $items = [...(new MonetaNavigation($this->ownerCheck()))->items()];

        self::assertCount(1, $items);
        self::assertSame(NavigationArea::SETTINGS, $items[0]->area);
        self::assertSame(CoreNavigationAreas::SECTION_CONNECTIONS, $items[0]->section);
        self::assertSame(MonetaController::ROUTE, $items[0]->route);
        self::assertSame('moneta.title', $items[0]->labelKey);
    }

    public function testAMemberDoesNotSeeIt(): void
    {
        $this->role = Role::Member;

        self::assertSame([], [...(new MonetaNavigation($this->ownerCheck()))->items()]);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Navigation;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Moneta\Infrastructure\Controller\MonetaController;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use Foresi\Ui\Contract\Navigation\NavigationItemProvider;

/**
 * MONETA in the settings, among the connections, for the owners: only they connect a token.
 */
final readonly class MonetaNavigation implements NavigationItemProvider
{
    public function __construct(private OwnerCheck $owners)
    {
    }

    public function items(): iterable
    {
        if ($this->owners->isOwner()) {
            yield new NavigationItem(NavigationArea::SETTINGS, 'moneta.title', 'landmark', MonetaController::ROUTE, weight: 19, routePrefixes: ['app_moneta'], section: CoreNavigationAreas::SECTION_CONNECTIONS);
        }
    }
}

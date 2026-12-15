<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Integration\Ui\Navigation;

use Foresi\Privacy\Application\PrivacyAccess;
use Foresi\Privacy\Integration\Ui\Controller\PrivacyController;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use Foresi\Ui\Contract\Navigation\NavigationItemProvider;

/**
 * The requests of people about their data under Settings, for the owners.
 */
final readonly class PrivacyNavigation implements NavigationItemProvider
{
    public function __construct(private PrivacyAccess $access)
    {
    }

    public function items(): iterable
    {
        if (!$this->access->isOwner()) {
            return;
        }
        yield new NavigationItem(NavigationArea::SETTINGS, 'nav.item.privacy', 'lock', PrivacyController::ROUTE, weight: 14, routePrefixes: ['privacy_'], section: CoreNavigationAreas::SECTION_FIRM);
    }
}

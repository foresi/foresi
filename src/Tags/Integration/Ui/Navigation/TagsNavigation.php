<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Integration\Ui\Navigation;

use Foresi\Tags\Application\TagsAccess;
use Foresi\Tags\Integration\Ui\Controller\TagController;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use Foresi\Ui\Contract\Navigation\NavigationItemProvider;

/**
 * The tags of the firm under Settings, for the owners and members.
 */
final readonly class TagsNavigation implements NavigationItemProvider
{
    public function __construct(private TagsAccess $access)
    {
    }

    public function items(): iterable
    {
        if (!$this->access->isStaff()) {
            return;
        }
        yield new NavigationItem(NavigationArea::SETTINGS, 'nav.item.tags', 'tag', TagController::ROUTE, weight: 16, routePrefixes: ['tags_'], section: CoreNavigationAreas::SECTION_FIRM);
    }
}

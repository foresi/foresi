<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Navigation;

use Foresi\Identity\Integration\Ui\Controller\EmailController;
use Foresi\Identity\Integration\Ui\Controller\PasskeyController;
use Foresi\Identity\Integration\Ui\Controller\PasswordController;
use Foresi\Identity\Integration\Ui\Controller\ProfileController;
use Foresi\Identity\Integration\Ui\Controller\TwoFactorSetupController;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use Foresi\Ui\Contract\Navigation\NavigationItemProvider;

/**
 * Identity's part of the person's own account, for every role: the profile, the
 * password, the passkeys, the sign-in e-mail and the two-factor sign-in. The other modules add theirs to the same area.
 */
final readonly class ProfileNavigation implements NavigationItemProvider
{
    public function items(): iterable
    {
        yield new NavigationItem(NavigationArea::PROFILE, 'nav.item.profile', 'user', ProfileController::ROUTE, weight: 10, routePrefixes: ['app_account_profile'], section: CoreNavigationAreas::SECTION_PROFILE);
        yield new NavigationItem(NavigationArea::PROFILE, 'nav.item.password', 'key-round', PasswordController::ROUTE, weight: 10, routePrefixes: ['app_account_password'], section: CoreNavigationAreas::SECTION_SECURITY);
        yield new NavigationItem(NavigationArea::PROFILE, 'nav.item.passkeys', 'fingerprint', PasskeyController::ROUTE, weight: 12, routePrefixes: ['app_account_passkeys'], section: CoreNavigationAreas::SECTION_SECURITY);
        yield new NavigationItem(NavigationArea::PROFILE, 'nav.item.email', 'mail', EmailController::ROUTE, weight: 15, routePrefixes: ['app_account_email'], section: CoreNavigationAreas::SECTION_SECURITY);
        yield new NavigationItem(NavigationArea::PROFILE, 'nav.item.two_factor', 'lock', TwoFactorSetupController::SETUP_ROUTE, weight: 20, routePrefixes: ['app_two_factor'], section: CoreNavigationAreas::SECTION_SECURITY);
    }
}

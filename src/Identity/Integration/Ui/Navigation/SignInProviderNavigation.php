<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Navigation;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Application\Provider\ExternalIdentities;
use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Controller\LinkedAccountController;
use Foresi\Identity\Integration\Ui\Controller\SignInProviderController;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use Foresi\Ui\Contract\Navigation\NavigationItemProvider;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Sign-in providers in the firm's settings, for owners (ADR 0060), and Linked
 * accounts in the security part of a person's account, once the instance has a
 * provider on or the person has an account linked.
 */
final readonly class SignInProviderNavigation implements NavigationItemProvider
{
    public function __construct(
        private OwnerCheck $owner,
        private StaffCheck $staff,
        private ManageSignInProviders $providers,
        private ExternalIdentities $identities,
        private Security $security,
    ) {
    }

    public function items(): iterable
    {
        if ($this->staff->isStaff() && $this->owner->isOwner()) {
            yield new NavigationItem(NavigationArea::SETTINGS, 'nav.item.sign_in_providers', 'log-in', SignInProviderController::ROUTE, weight: 14, routePrefixes: ['app_sign_in_providers'], section: CoreNavigationAreas::SECTION_FIRM);
        }
        $user = $this->security->getUser();
        if ($user instanceof SecurityUser && ([] !== $this->providers->enabled() || [] !== $this->identities->of($user->id()))) {
            yield new NavigationItem(NavigationArea::PROFILE, 'nav.item.linked_accounts', 'link-2', LinkedAccountController::ROUTE, weight: 13, routePrefixes: ['app_account_linked_accounts'], section: CoreNavigationAreas::SECTION_SECURITY);
        }
    }
}

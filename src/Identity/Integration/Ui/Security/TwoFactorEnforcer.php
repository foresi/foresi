<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Foresi\Identity\Infrastructure\Security\ApiFirewalls;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Controller\InvitationController;
use Foresi\Identity\Integration\Ui\Controller\LanguageController;
use Foresi\Identity\Integration\Ui\Controller\PasswordController;
use Foresi\Identity\Integration\Ui\Controller\ReauthenticationController;
use Foresi\Identity\Integration\Ui\Controller\TwoFactorSetupController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * With APP_REQUIRE_2FA on, a user signed in without two-factor sign-in reaches
 * no page but its enrolment (and signing out) until they have set it up. A
 * request signed in with a personal API token is left alone: only someone who
 * had two-factor sign-in when it was issued has one. So is a session a trusted
 * provider signed in with its own multi-factor sign-in (ProviderMfaToken).
 */
final readonly class TwoFactorEnforcer
{
    private const array OPEN_ROUTES = [
        TwoFactorSetupController::SETUP_ROUTE,
        TwoFactorSetupController::RECOVERY_CODES_ROUTE,
        // The enrolment may first ask the person to confirm it is them.
        ReauthenticationController::ROUTE,
        // A breached password is changed first (BreachedPasswordGate).
        PasswordController::BREACHED_ROUTE,
        LanguageController::ROUTE,
        // Accepting first; the enrolment follows on the page it leads to.
        InvitationController::ROUTE,
        'app_logout',
    ];

    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urls,
        #[Autowire(env: 'bool:APP_REQUIRE_2FA')] private bool $required,
    ) {
    }

    // After the firewall (priority 8).
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$this->required || !$event->isMainRequest() || \in_array($event->getRequest()->attributes->get('_route'), self::OPEN_ROUTES, true)) {
            return;
        }
        if (\in_array($this->security->getFirewallConfig($event->getRequest())?->getName(), ApiFirewalls::NAMES, true)) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof SecurityUser || $user->hasTwoFactor() || $this->security->getToken() instanceof ProviderMfaToken || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return;
        }
        $event->setResponse(new RedirectResponse($this->urls->generate(TwoFactorSetupController::SETUP_ROUTE)));
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Foresi\Identity\Application\CheckPasswordAtSignIn;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Controller\LanguageController;
use Foresi\Identity\Integration\Ui\Controller\PasswordController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A password found in a known breach is changed at sign-in. Once the password
 * is right, CheckPasswordAtSignIn looks it up (once in 30 days); a breached
 * one marks this session, and the session reaches no page but the change (and
 * signing out) until a new password is set. The page first asked for comes
 * after it. Signing in with a two-factor code still asks for the code first.
 */
final readonly class BreachedPasswordGate
{
    private const string PASSWORD = '_foresi_breach_check_password';
    private const string SESSION_KEY = '_foresi_breached_password';
    private const string TARGET_KEY = '_foresi_breached_password_target';
    private const array OPEN_ROUTES = [
        PasswordController::BREACHED_ROUTE,
        LanguageController::ROUTE,
        'app_logout',
    ];

    public function __construct(
        private CheckPasswordAtSignIn $check,
        private Security $security,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * Keeps the typed password on the passport for the check after a
     * successful sign-in: the credentials listener (priority 0) erases it.
     */
    #[AsEventListener(event: CheckPassportEvent::class, priority: 1, dispatcher: 'security.event_dispatcher.main')]
    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $credentials = $event->getPassport()->getBadge(PasswordCredentials::class);
        if ($credentials instanceof PasswordCredentials && !$credentials->isResolved()) {
            $event->getPassport()->setAttribute(self::PASSWORD, $credentials->getPassword());
        }
    }

    #[AsEventListener(event: LoginSuccessEvent::class, dispatcher: 'security.event_dispatcher.main')]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        $password = $passport->getAttribute(self::PASSWORD);
        $passport->setAttribute(self::PASSWORD, null);
        $user = $event->getUser();
        if (!\is_string($password) || !$user instanceof SecurityUser || !$event->getRequest()->hasSession()) {
            return;
        }
        if ($this->check->mustChange($user->id(), $password)) {
            $event->getRequest()->getSession()->set(self::SESSION_KEY, true);
        }
    }

    // After the firewall (priority 8), before the two-factor enrolment (priority 4).
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // A stateless route (the token endpoint, the API) must not touch the session.
        if (!$event->isMainRequest() || true === $request->attributes->get('_stateless') || !$request->hasPreviousSession() || !self::isRequired($request->getSession())
            || \in_array($request->attributes->get('_route'), self::OPEN_ROUTES, true)) {
            return;
        }
        if (!$this->security->getUser() instanceof SecurityUser || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return;
        }
        $session = $request->getSession();
        if ($request->isMethod('GET') && !$session->has(self::TARGET_KEY)) {
            $session->set(self::TARGET_KEY, $request->getRequestUri());
        }
        $event->setResponse(new RedirectResponse($this->urls->generate(PasswordController::BREACHED_ROUTE)));
    }

    public static function isRequired(SessionInterface $session): bool
    {
        return true === $session->get(self::SESSION_KEY);
    }

    /**
     * The password is changed: the session goes on, to the page first asked for.
     *
     * @return string|null the path of that page
     */
    public static function release(SessionInterface $session): ?string
    {
        $session->remove(self::SESSION_KEY);
        $target = $session->remove(self::TARGET_KEY);

        // A path of this instance only, never another host (//host/path).
        return \is_string($target) && str_starts_with($target, '/') && !str_starts_with($target, '//') ? $target : null;
    }
}

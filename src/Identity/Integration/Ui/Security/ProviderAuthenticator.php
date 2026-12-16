<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Foresi\Identity\Application\Provider\AttemptPurpose;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\ProviderSignIn;
use Foresi\Identity\Integration\Ui\Controller\LoginController;
use Foresi\Identity\Integration\Ui\Controller\ProviderSignInController;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Signs a person in with a sign-in provider in the session firewall (ADR
 * 0060), when the provider sends them back from a sign-in attempt; the way
 * back from linking an account is the controller's. The attempt is used once,
 * whatever the answer. The token is the firewall's usual one, so a person with
 * an authenticator app is asked for its code next, as after a password: in this
 * release Foresi does not take the provider's word for a second factor.
 */
#[AsAlias(self::SERVICE)]
final class ProviderAuthenticator extends AbstractAuthenticator
{
    use TargetPathTrait;
    /** The id the session firewall names it by (IdentityBundle), which does not load Ui's classes. */
    public const string SERVICE = 'foresi.provider_authenticator';

    public function __construct(
        private readonly ProviderSignIn $signIn,
        private readonly ProviderCallback $callback,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('GET')
            && ProviderSignInController::CALLBACK_ROUTE === $request->attributes->get('_route')
            && AttemptPurpose::SignIn === $this->callback->peek($request)?->purpose;
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $attempt = $this->callback->take($request);
        try {
            $user = $this->signIn->signIn($attempt, $this->callback->response($request), $this->callback->uri());
        } catch (ProviderRefused $refused) {
            throw new CustomUserMessageAuthenticationException(ProviderSignInController::errorKey($refused), [], 0, $refused);
        }

        return new SelfValidatingPassport(new UserBadge($user->email()));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): RedirectResponse
    {
        $target = $this->getTargetPath($request->getSession(), $firewallName);
        $this->removeTargetPath($request->getSession(), $firewallName);

        return new RedirectResponse($target ?? $this->urls->generate('app_dashboard'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): RedirectResponse
    {
        $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);

        return new RedirectResponse($this->urls->generate(LoginController::ROUTE));
    }
}

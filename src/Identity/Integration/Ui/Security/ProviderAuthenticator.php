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
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Signs a person in with a sign-in provider in the session firewall (ADR
 * 0060), when the provider sends them back from a sign-in attempt; the way
 * back from linking an account or accepting an invitation is the controller's,
 * which signs the new person in here too. The attempt is used once, whatever
 * the answer. The token is the firewall's usual one, so a person with an
 * authenticator app is asked for its code next, as after a password; only when
 * the owner trusts the provider's multi-factor sign-in and the ID token says
 * the person used it is it a ProviderMfaToken, which asks for no code.
 */
#[AsAlias(self::SERVICE)]
final class ProviderAuthenticator extends AbstractAuthenticator
{
    use TargetPathTrait;
    /** The id the session firewall names it by (IdentityBundle), which does not load Ui's classes. */
    public const string SERVICE = 'foresi.provider_authenticator';
    /** The passport attribute that says the provider's sign-in counts as a second factor. */
    public const string MULTI_FACTOR = 'provider_multi_factor';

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
            $signedIn = $this->signIn->signIn($attempt, $this->callback->response($request), $this->callback->uri());
        } catch (ProviderRefused $refused) {
            throw new CustomUserMessageAuthenticationException(ProviderSignInController::errorKey($refused), [], 0, $refused);
        }
        $passport = new SelfValidatingPassport(new UserBadge($signedIn->user->email()));
        $passport->setAttribute(self::MULTI_FACTOR, $signedIn->multiFactor);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();

        return true === $passport->getAttribute(self::MULTI_FACTOR)
            ? new ProviderMfaToken($user, $firewallName, $user->getRoles())
            : new PostAuthenticationToken($user, $firewallName, $user->getRoles());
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

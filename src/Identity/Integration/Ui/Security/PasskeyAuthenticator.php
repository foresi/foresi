<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Passkey\SignInWithPasskey;
use Foresi\Identity\Integration\Ui\Controller\LoginController;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Signs a person in with a passkey in the session firewall (ADR 0059). The
 * sign-in page asked for the options (LoginController::passkeyOptions), the
 * browser answered with a passkey the person verified themselves on, and the
 * answer comes here with the CSRF token of the sign-in form. The ceremony
 * state of the session is used once, whatever the answer. A passkey that
 * verifies signs the person in with a PasskeyToken, which asks for no second
 * factor; one that does not is the same refusal on the sign-in page, whichever
 * check failed.
 */
#[AsAlias(self::SERVICE)]
final class PasskeyAuthenticator extends AbstractAuthenticator
{
    use TargetPathTrait;
    /** The id the session firewall names it by (IdentityBundle), which does not load Ui's classes. */
    public const string SERVICE = 'foresi.passkey_authenticator';

    public const string STATE_KEY = 'identity.passkey_sign_in';
    public const string FAILED = 'passkeys.error.sign_in_failed';
    public const string EXPIRED = 'passkeys.error.sign_in_expired';

    public function __construct(
        private readonly SignInWithPasskey $signIn,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && LoginController::PASSKEY_ROUTE === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $session = $request->getSession();
        $state = $session->get(self::STATE_KEY);
        $session->remove(self::STATE_KEY);
        $csrf = new CsrfTokenBadge('authenticate', $request->request->getString('_csrf_token'));
        try {
            $user = $this->signIn->finish(\is_string($state) ? $state : '', $request->request->getString('credential'));
        } catch (PasskeyRefused $refused) {
            throw new CustomUserMessageAuthenticationException(PasskeyRefused::EXPIRED === $refused->reason() ? self::EXPIRED : self::FAILED, [], 0, $refused);
        }

        // Keep me signed in, ticked on the sign-in page, comes along with the passkey's answer.
        return new SelfValidatingPassport(new UserBadge($user->email()), [$csrf, new RememberMeBadge()]);
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();

        return new PasskeyToken($user, $firewallName, $user->getRoles());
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

    /**
     * Begins a ceremony for the sign-in page: the options leave, the state stays in the session.
     */
    public function begin(SessionInterface $session): string
    {
        $challenge = $this->signIn->begin();
        $session->set(self::STATE_KEY, $challenge->state);

        return $challenge->options;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\ResetPassword;
use Foresi\Identity\Integration\Ui\Security\PasskeyAuthenticator;
use Foresi\Shared\Infrastructure\Security\PublicRoute;
use Scheb\TwoFactorBundle\Controller\FormController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * The sign-in pages of the session firewall, which exists only with Ui
 * (IdentityBundle): the password, a passkey or a sign-in provider, signing out
 * and the code step after the password.
 */
#[OpenToGuest]
final class LoginController extends AbstractController
{
    public const string ROUTE = 'app_login';
    public const string PASSKEY_ROUTE = 'app_login_passkey';
    public const string PASSKEY_OPTIONS_ROUTE = 'app_login_passkey_options';
    public const string TWO_FACTOR_ROUTE = '2fa_login';
    public const string TWO_FACTOR_CHECK_ROUTE = '2fa_login_check';

    public function __construct(
        #[Autowire(service: 'scheb_two_factor.form_controller')]
        private readonly FormController $twoFactorForm,
        private readonly PasskeyAuthenticator $passkeys,
        private readonly ManageSignInProviders $providers,
        private readonly ResetPassword $resets,
    ) {
    }

    #[Route('/login', name: self::ROUTE, methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication): Response
    {
        return $this->render('@Identity/login.html.twig', [
            'lastUsername' => $authentication->getLastUsername(),
            'error' => $authentication->getLastAuthenticationError(),
            'providers' => $this->providers->enabled(),
            'passwordReset' => $this->resets->available(),
        ]);
    }

    /**
     * The options of a passkey sign-in (ADR 0059), asked by the sign-in page when it opens, for
     * the browser's passkey autofill, and again when the person presses Sign in with a passkey.
     * Each call begins a new ceremony; only the latest one of the session can finish. POST, so no
     * cache keeps the challenge.
     */
    #[Route('/login/passkey/options', name: self::PASSKEY_OPTIONS_ROUTE, defaults: [PublicRoute::DEFAULT => true], methods: ['POST'])]
    public function passkeyOptions(Request $request): JsonResponse
    {
        $response = JsonResponse::fromJsonString($this->passkeys->begin($request->getSession()));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The browser's answer; PasskeyAuthenticator signs the person in here.
     */
    #[Route('/login/passkey', name: self::PASSKEY_ROUTE, defaults: [PublicRoute::DEFAULT => true], methods: ['POST'])]
    public function passkey(): never
    {
        throw new \LogicException('The firewall intercepts this route.');
    }

    /**
     * POST only, with the CSRF token of the user menu form: a link or an image
     * tag on another site can never sign the user out.
     */
    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('The firewall intercepts this route.');
    }

    /**
     * The code step after the password, rendered by the two-factor bundle with
     * the template IdentityBundle gives it.
     */
    #[Route('/login/code', name: self::TWO_FACTOR_ROUTE)]
    public function twoFactor(Request $request): Response
    {
        return $this->twoFactorForm->form($request);
    }

    /**
     * The firewall checks the code here.
     */
    #[Route('/login/code/check', name: self::TWO_FACTOR_CHECK_ROUTE, methods: ['POST'])]
    public function twoFactorCheck(): never
    {
        throw new \LogicException('The firewall intercepts this route.');
    }
}

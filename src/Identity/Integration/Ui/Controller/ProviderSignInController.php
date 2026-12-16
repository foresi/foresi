<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\Provider\AttemptPurpose;
use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\ProviderSignIn;
use Foresi\Identity\Domain\InvitationToken;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Security\ProviderCallback;
use Foresi\Shared\Infrastructure\Security\PublicRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The trip to a sign-in provider and back (ADR 0060). "Continue with <name>"
 * on the sign-in page is a link here, which sends the person to the provider:
 * a link, not a form, since the page's forms may only post to Foresi
 * (Content-Security-Policy form-action), and the state of the attempt, not a
 * CSRF token, is what ties the way back to this browser. The provider sends
 * every person back to one address: ProviderAuthenticator signs them in there,
 * and a person linking an account or accepting an invitation comes back here.
 * "Continue with <name>" on an invitation's page starts the same trip for it;
 * back here, the account at the provider is kept for the invitation's page,
 * where the person chooses a password (InvitationController).
 */
#[OpenToGuest]
final class ProviderSignInController extends AbstractController
{
    public const string START_ROUTE = 'app_login_provider';
    public const string CALLBACK_ROUTE = 'app_login_provider_callback';
    public const string INVITATION_ROUTE = 'app_invitation_provider';

    public function __construct(
        private readonly ProviderSignIn $signIn,
        private readonly ProviderCallback $callback,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/login/provider/{id}', name: self::START_ROUTE, requirements: ['id' => Requirement::UUID], defaults: [PublicRoute::DEFAULT => true], methods: ['GET'])]
    public function start(string $id, Request $request): RedirectResponse
    {
        if ($this->isGranted('IS_AUTHENTICATED')) {
            return $this->redirectToRoute('app_dashboard');
        }
        try {
            $redirect = $this->signIn->begin($id, AttemptPurpose::SignIn, null, $this->callback->uri());
        } catch (ProviderRefused $refused) {
            return $this->refused($request, $refused);
        }
        $this->callback->keep($request->getSession(), $redirect->attempt);

        return $this->redirect($redirect->url);
    }

    #[Route('/invitation/{token}/provider/{id}', name: self::INVITATION_ROUTE, requirements: ['token' => InvitationToken::PATTERN, 'id' => Requirement::UUID], defaults: [PublicRoute::DEFAULT => true], methods: ['GET'])]
    public function invitation(string $token, string $id, Request $request): RedirectResponse
    {
        if ($this->isGranted('IS_AUTHENTICATED')) {
            return $this->redirectToRoute(InvitationController::ROUTE, ['token' => $token]);
        }
        try {
            $redirect = $this->signIn->begin($id, AttemptPurpose::Invitation, null, $this->callback->uri(), $token);
        } catch (ProviderRefused $refused) {
            $this->addFlash(InvitationController::FLASH_ERROR, self::errorKey($refused));

            return $this->redirectToRoute(InvitationController::ROUTE, ['token' => $token]);
        } catch (InvitationRefused) {
            return $this->redirectToRoute(InvitationController::ROUTE, ['token' => $token]);
        }
        $this->callback->keep($request->getSession(), $redirect->attempt);

        return $this->redirect($redirect->url);
    }

    /**
     * The way back. A sign-in never reaches this action (ProviderAuthenticator answers it); a
     * link and an invitation do, as does an answer whose attempt is gone.
     */
    #[Route('/login/provider/callback', name: self::CALLBACK_ROUTE, defaults: [PublicRoute::DEFAULT => true], methods: ['GET'])]
    public function callback(Request $request): RedirectResponse
    {
        $attempt = $this->callback->take($request);
        if (AttemptPurpose::Invitation === $attempt?->purpose) {
            return $this->invitationAnswer($request, $attempt);
        }
        $me = $this->getUser();
        if (!$me instanceof SecurityUser) {
            return $this->refused($request, ProviderRefused::expired());
        }
        try {
            $this->signIn->link($attempt, $this->callback->response($request), $this->callback->uri(), $me->id());
            $this->addFlash('success', $this->translator->trans('linked_accounts.flash.linked'));
        } catch (ProviderRefused $refused) {
            $this->addFlash('error', $this->translator->trans(self::errorKey($refused)));
        }

        return $this->redirectToRoute(LinkedAccountController::ROUTE);
    }

    /**
     * The message of a refusal on the sign-in page and in a person's linked accounts.
     */
    public static function errorKey(ProviderRefused $refused): string
    {
        return 'providers.error.'.$refused->reason();
    }

    /**
     * Keeps the account at the provider for the invitation's page; a refusal goes back there with its reason.
     */
    private function invitationAnswer(Request $request, AuthorizationAttempt $attempt): RedirectResponse
    {
        $token = (string) $attempt->invitationToken;
        try {
            $link = $this->signIn->invitation($attempt, $this->callback->response($request), $this->callback->uri());
            $request->getSession()->set(InvitationController::SESSION_LINK, $link->toArray());
        } catch (ProviderRefused $refused) {
            $this->addFlash(InvitationController::FLASH_ERROR, self::errorKey($refused));
        } catch (InvitationRefused) {
            // The invitation's page says why it can no longer be accepted.
        }

        return $this->redirectToRoute(InvitationController::ROUTE, ['token' => $token]);
    }

    private function refused(Request $request, ProviderRefused $refused): RedirectResponse
    {
        $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new CustomUserMessageAuthenticationException(self::errorKey($refused), [], 0, $refused));

        return $this->redirectToRoute(LoginController::ROUTE);
    }
}

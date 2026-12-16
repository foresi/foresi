<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\PasswordPolicy;
use Foresi\Identity\Application\PasswordRefused;
use Foresi\Identity\Application\PasswordResetRefused;
use Foresi\Identity\Application\ResetPassword;
use Foresi\Identity\Domain\PasswordResetToken;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Mail\SystemPasswordResetMailer;
use Foresi\Shared\Infrastructure\Security\PublicRoute;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Forgot password (OWASP Forgot Password Cheat Sheet; Symfony's ResetPasswordBundle):
 * the sign-in page links to a form that takes the e-mail and always answers the
 * same, "if an account signs in with it, a link is on its way", so nobody learns
 * who has an account. The link opens a page that asks for the new password, so a
 * mail scanner opening it changes nothing. Afterwards the person signs in with
 * the new password, and their second factor if they have one.
 *
 * Throttled per address (3 an hour, silently: the answer stays the same, only no
 * mail goes out) and per client (10 in 15 minutes, which says so, as it tells
 * nothing about an account). The page of the link shares the client budget of
 * invitation links, so guessing a link stays hopeless.
 */
#[OpenToGuest]
final class PasswordResetController extends AbstractController
{
    public const string FORGOT_ROUTE = 'app_password_forgot';
    public const string RESET_ROUTE = SystemPasswordResetMailer::RESET_ROUTE;
    public const string FORGOT_TOKEN = 'password_forgot';
    public const string RESET_TOKEN = 'password_reset';

    public function __construct(
        private readonly ResetPassword $resets,
        private readonly PasswordPolicy $policy,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.password_reset_address')]
        private readonly RateLimiterFactoryInterface $addressLimiter,
        #[Autowire(service: 'limiter.password_reset_client')]
        private readonly RateLimiterFactoryInterface $clientLimiter,
        #[Autowire(service: 'limiter.invitation_link')]
        private readonly RateLimiterFactoryInterface $linkLimiter,
    ) {
    }

    #[Route('/login/forgot', name: self::FORGOT_ROUTE, defaults: [PublicRoute::DEFAULT => true], methods: ['GET', 'POST'])]
    public function forgot(Request $request): Response
    {
        if (!$this->resets->available()) {
            return $this->render('@Identity/password/forgot.html.twig', ['step' => 'unavailable', 'email' => '', 'error' => null]);
        }
        if (!$request->isMethod('POST')) {
            return $this->render('@Identity/password/forgot.html.twig', ['step' => 'ask', 'email' => '', 'error' => null]);
        }
        $email = $request->request->getString('email');
        if (!$this->isCsrfTokenValid(self::FORGOT_TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $email = strtolower(trim($email));
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return $this->render('@Identity/password/forgot.html.twig', ['step' => 'ask', 'email' => $email, 'error' => $this->translator->trans('password.forgot.invalid')], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        $client = $this->clientLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$client->isAccepted()) {
            $minutes = max(1, (int) ceil(($client->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()) / 60));

            return $this->render('@Identity/password/forgot.html.twig', ['step' => 'ask', 'email' => $email, 'error' => $this->translator->trans('password.forgot.throttled', ['minutes' => $minutes])], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
        }
        // Keyed by the hash of the address, whether an account has it or not, so the budget tells nothing either.
        if ($this->addressLimiter->create(hash('sha256', $email))->consume()->isAccepted()) {
            try {
                $this->resets->request($email);
            } catch (PasswordResetRefused) {
                return $this->render('@Identity/password/forgot.html.twig', ['step' => 'unavailable', 'email' => '', 'error' => null]);
            }
        }

        return $this->render('@Identity/password/forgot.html.twig', ['step' => 'sent', 'email' => $email, 'error' => null, 'minutes' => User::PASSWORD_RESET_VALID_MINUTES]);
    }

    /**
     * The link from the mail: the new password on Set the password.
     */
    #[Route('/login/reset/{token}', name: self::RESET_ROUTE, requirements: ['token' => PasswordResetToken::PATTERN], defaults: [PublicRoute::DEFAULT => true], methods: ['GET', 'POST'])]
    public function reset(string $token, Request $request): Response
    {
        if (!$this->linkLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException();
        }
        $user = $this->resets->open($token);
        if (!$user instanceof User) {
            return $this->render('@Identity/password/reset.html.twig', ['step' => 'unknown', 'minutes' => User::PASSWORD_RESET_VALID_MINUTES], new Response(status: Response::HTTP_NOT_FOUND));
        }
        // Read in the person's language: nobody is signed in to say which.
        $request->setLocale($user->locale());
        if ($this->translator instanceof LocaleAwareInterface) {
            $this->translator->setLocale($user->locale());
        }
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::RESET_TOKEN, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Invalid CSRF token.');
            }
            try {
                $this->resets->reset($token, $request->request->getString('newPassword'));
                $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $user->email());
                $this->addFlash('success', $this->translator->trans('password.reset.flash'));

                return $this->redirectToRoute(LoginController::ROUTE);
            } catch (PasswordResetRefused) {
                return $this->render('@Identity/password/reset.html.twig', ['step' => 'unknown', 'minutes' => User::PASSWORD_RESET_VALID_MINUTES], new Response(status: Response::HTTP_NOT_FOUND));
            } catch (PasswordRefused $refused) {
                $error = $this->translator->trans('password.error.'.$refused->reason(), ['min' => $this->policy->minLength()]);
            }
        }

        return $this->render('@Identity/password/reset.html.twig', [
            'step' => 'reset',
            'email' => $user->email(),
            'min' => $this->policy->minLength(),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}

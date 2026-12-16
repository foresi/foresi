<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\AcceptInvitation;
use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\OpenInvitation;
use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\PasswordPolicy;
use Foresi\Identity\Application\PasswordRefused;
use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Domain\InvitationState;
use Foresi\Identity\Domain\InvitationToken;
use Foresi\Identity\Infrastructure\Mail\SystemInvitationMailer;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Shared\Infrastructure\Security\PublicRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The page an invitation link opens. A new person chooses a name and a password
 * and is signed in; someone with an account signs in first and then accepts. An
 * unknown, expired, revoked or used link gets a page that says so. The two-factor
 * enrolment follows as on every sign-in.
 *
 * A new person may also continue with a sign-in provider the owner turned on
 * (ADR 0060). Back from it, the account is made without a password, linked to
 * theirs at the provider, and they are signed in (ProviderSignInController).
 */
#[OpenToGuest]
final class InvitationController extends AbstractController
{
    use TargetPathTrait;

    public const string ROUTE = SystemInvitationMailer::ACCEPT_ROUTE;
    public const string TOKEN = 'invitation';
    /**
     * The flash with the message key of a refusal, translated on the page: the page speaks the
     * language the owner chose for the invited person.
     */
    public const string FLASH_ERROR = 'invitation_error';
    private const int MAX_NAME = 255;

    public function __construct(
        private readonly AcceptInvitation $accepting,
        private readonly Security $security,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly PasswordPolicy $passwords,
        private readonly ManageSignInProviders $providers,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.invitation_link')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/invitation/{token}', name: self::ROUTE, requirements: ['token' => InvitationToken::PATTERN], defaults: [PublicRoute::DEFAULT => true], methods: ['GET', 'POST'])]
    public function __invoke(string $token, Request $request): Response
    {
        if (!$this->limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException();
        }
        $open = $this->accepting->open($token);
        if (!$open instanceof OpenInvitation) {
            return $this->page('unknown', null, [], Response::HTTP_NOT_FOUND);
        }
        $signedIn = $this->security->getUser();
        if (!$signedIn instanceof SecurityUser) {
            // Someone without an account here reads the page in the language the owner chose for them.
            $request->setLocale($open->invitation->locale());
            if ($this->translator instanceof LocaleAwareInterface) {
                $this->translator->setLocale($open->invitation->locale());
            }
        }
        if (InvitationState::Pending !== $open->state) {
            return $this->page($open->state->value, $open, [], Response::HTTP_GONE);
        }
        $post = $request->isMethod('POST');
        if ($post && !$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        if ($signedIn instanceof SecurityUser) {
            if ($signedIn->getUserIdentifier() !== $open->invitation->email()) {
                return $this->page('other_user', $open, ['signedInAs' => $signedIn->getUserIdentifier()], Response::HTTP_CONFLICT);
            }
            if (!$post) {
                return $this->page('accept', $open);
            }

            return $this->acceptAsUser($token, $signedIn, $open);
        }
        if ($open->hasAccount) {
            // Back here once signed in.
            $this->saveTargetPath($request->getSession(), 'main', $request->getUri());

            return $this->page('sign_in', $open);
        }

        return $this->newAccount($token, $request, $open, $post);
    }

    private function acceptAsUser(string $token, SecurityUser $user, OpenInvitation $open): Response
    {
        try {
            $this->accepting->asUser($token, $user->id());
        } catch (InvitationRefused $refused) {
            return $this->page('member' === $refused->reason ? 'member' : 'unknown', $open, [], Response::HTTP_CONFLICT);
        }

        return $this->redirectToRoute('app_dashboard');
    }

    private function newAccount(string $token, Request $request, OpenInvitation $open, bool $post): Response
    {
        $values = ['name' => $open->invitation->displayName()];
        $errors = $post ? $this->checked($request, $values) : [];
        if ($post && [] === $errors) {
            try {
                $user = $this->accepting->asNewUser($token, $values['name'], $this->hash($request));
            } catch (InvitationRefused) {
                return $this->page('unknown', $open, [], Response::HTTP_CONFLICT);
            }
            $this->security->login(SecurityUser::fromUser($user), 'form_login', 'main');

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->page('new_account', $open, ['values' => $values, 'errors' => $errors, 'providers' => $this->providers->enabled()], [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * The errors of the name and the password the person sent; the name goes into the values.
     *
     * @param array{name: string} $values
     *
     * @return array<string, string>
     */
    private function checked(Request $request, array &$values): array
    {
        $errors = [];
        $values['name'] = mb_substr(trim($request->request->getString('name')), 0, self::MAX_NAME);
        $password = $request->request->getString('password');
        if ('' === $values['name']) {
            $errors['name'] = $this->translator->trans('invitation.error.name');
        }
        try {
            $this->passwords->check($password);
            if ($password !== $request->request->getString('password_repeat')) {
                $errors['password_repeat'] = $this->translator->trans('invitation.error.password_mismatch');
            }
        } catch (PasswordRefused $refused) {
            $errors['password'] = $this->translator->trans('password.error.'.$refused->reason(), ['min' => $this->passwords->minLength()]);
        }

        return $errors;
    }

    private function hash(Request $request): string
    {
        return $this->hashers->getPasswordHasher(SecurityUser::class)->hash($request->request->getString('password'));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function page(string $step, ?OpenInvitation $open, array $extra = [], int $status = Response::HTTP_OK): Response
    {
        return $this->render('@Identity/invitation.html.twig', [
            'step' => $step,
            'invitation' => $open?->invitation,
            'organisation' => $open?->organisation,
            'minPassword' => $this->passwords->minLength(),
        ] + $extra, new Response(status: $status));
    }
}

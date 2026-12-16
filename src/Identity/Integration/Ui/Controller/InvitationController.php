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
use Foresi\Identity\Application\Provider\InvitationLink;
use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\ProviderSignIn;
use Foresi\Identity\Domain\InvitationState;
use Foresi\Identity\Domain\InvitationToken;
use Foresi\Identity\Infrastructure\Mail\SystemInvitationMailer;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Security\ProviderAuthenticator;
use Foresi\Shared\Infrastructure\Security\PublicRoute;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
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
 * (ADR 0060). Back from it, they choose only a password, with the name the
 * provider gave filled in, and the account at the provider is linked to the new
 * account: from then on they sign in with either. The provider's account is
 * kept in the session (SESSION_LINK) until then, for this invitation only.
 */
#[OpenToGuest]
final class InvitationController extends AbstractController
{
    use TargetPathTrait;

    public const string ROUTE = SystemInvitationMailer::ACCEPT_ROUTE;
    public const string TOKEN = 'invitation';
    public const string SESSION_LINK = 'identity.invitation_link';
    /**
     * The flash with the message key of a refusal, translated on the page: the page speaks the
     * language the owner chose for the invited person.
     */
    public const string FLASH_ERROR = 'invitation_error';
    /** The query that forgets the provider's account and goes back to a password only. */
    public const string WITHOUT_PROVIDER = 'without_provider';
    private const int MAX_NAME = 255;

    public function __construct(
        private readonly AcceptInvitation $accepting,
        private readonly Security $security,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly PasswordPolicy $passwords,
        private readonly ManageSignInProviders $providers,
        private readonly ProviderSignIn $providerSignIn,
        private readonly ClockInterface $clock,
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
        $link = $this->link($request->getSession(), $token, $request->query->has(self::WITHOUT_PROVIDER));
        if ($link instanceof InvitationLink) {
            return $this->providerAccount($token, $request, $open, $post, $link);
        }

        return $this->newAccount($token, $request, $open, $post);
    }

    /**
     * The account at a provider kept for this invitation, while it is fresh; any other is forgotten.
     */
    private function link(SessionInterface $session, string $token, bool $forget): ?InvitationLink
    {
        $link = InvitationLink::fromArray($session->get(self::SESSION_LINK));
        if ($forget || !$link instanceof InvitationLink || !$link->isFor($token, $this->clock->now())) {
            $session->remove(self::SESSION_LINK);

            return null;
        }

        return $link;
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
     * Back from a provider: the person chooses a password, and the account it makes is linked
     * to theirs at the provider. A provider whose multi-factor sign-in the owner trusts, and
     * which says the person used it, signs them in without a second factor here.
     */
    private function providerAccount(string $token, Request $request, OpenInvitation $open, bool $post, InvitationLink $link): Response
    {
        $name = mb_substr(trim($link->identity->name ?? ''), 0, self::MAX_NAME);
        $values = ['name' => '' === $name ? $open->invitation->displayName() : $name];
        $errors = $post ? $this->checked($request, $values) : [];
        if ($post && [] === $errors) {
            $request->getSession()->remove(self::SESSION_LINK);
            try {
                $signedIn = $this->providerSignIn->acceptInvitation($link, $values['name'], $this->hash($request));
            } catch (InvitationRefused) {
                return $this->page('unknown', $open, [], Response::HTTP_CONFLICT);
            } catch (ProviderRefused $refused) {
                $this->addFlash(self::FLASH_ERROR, ProviderSignInController::errorKey($refused));

                return $this->redirectToRoute(self::ROUTE, ['token' => $token]);
            }
            $this->security->login(SecurityUser::fromUser($signedIn->user), ProviderAuthenticator::SERVICE, 'main', [], [ProviderAuthenticator::MULTI_FACTOR => $signedIn->multiFactor]);

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->page('provider_account', $open, ['values' => $values, 'errors' => $errors, 'link' => $link], [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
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

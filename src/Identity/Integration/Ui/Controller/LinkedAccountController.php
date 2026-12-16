<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\Provider\AttemptPurpose;
use Foresi\Identity\Application\Provider\ManageExternalIdentities;
use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\ProviderSignIn;
use Foresi\Identity\Application\View\SignInProviderLists;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Column\SignInProviderColumns;
use Foresi\Identity\Integration\Ui\Security\ProviderCallback;
use Foresi\Identity\Integration\Ui\Security\RequiresReauthentication;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A person's accounts at the instance's sign-in providers, in the security
 * part of their account (ADR 0060). Link an account opens a dialog with the
 * providers not linked yet, after the person confirms it is them; choosing one
 * sends them to the provider and back. Each linked account's menu unlinks it,
 * after the same confirmation. Linking and unlinking each send a notice by
 * e-mail. Every role links its own accounts, guests too.
 */
#[OpenToGuest]
final class LinkedAccountController extends AbstractController
{
    public const string ROUTE = 'app_account_linked_accounts';
    public const string LINK_ROUTE = 'app_account_linked_accounts_link';
    public const string START_ROUTE = 'app_account_linked_accounts_start';
    public const string UNLINK_ROUTE = 'app_account_linked_accounts_unlink';
    public const string TOKEN = 'linked_accounts';

    /**
     * @param ListTables<WorkingState> $listTable
     */
    public function __construct(
        private readonly ManageExternalIdentities $identities,
        private readonly ManageSignInProviders $providers,
        private readonly ProviderSignIn $signIn,
        private readonly ProviderCallback $callback,
        private readonly TranslatorInterface $translator,
        private readonly SignInProviderLists $lists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
    ) {
    }

    #[Route('/account/linked-accounts', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] SecurityUser $me): Response
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->linked();
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $mine = $this->identities->of($me->id());
        $page = $this->listTable->of($slot, $list, SignInProviderColumns::LINKED_LIST, self::ROUTE, 'linked', $mine, $this->row(...), $this->valueOf(...), fn (ExternalIdentity $identity): string => $this->identities->providerName($identity), $this->translator->trans('linked_accounts.search'));

        return $this->render('@Identity/linked_accounts/index.html.twig', [
            'linked' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'linkable' => [] !== $this->linkable($me),
            'providers' => [] !== $this->providers->enabled(),
        ]);
    }

    /**
     * The providers the person may link an account at, in a dialog.
     */
    #[Route('/account/linked-accounts/link', name: self::LINK_ROUTE, methods: ['GET'])]
    #[RequiresReauthentication(RequiresReauthentication::LINKED_ACCOUNT)]
    public function link(#[CurrentUser] SecurityUser $me): Response
    {
        return $this->render('@Identity/linked_accounts/link.html.twig', ['providers' => $this->linkable($me)]);
    }

    /**
     * Sends the person to the provider to link their account there. A link, not a form, for the
     * same reason as the sign-in (ProviderSignInController); the attempt names the person.
     */
    #[Route('/account/linked-accounts/link/{id}', name: self::START_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    #[RequiresReauthentication(RequiresReauthentication::LINKED_ACCOUNT)]
    public function start(string $id, Request $request, #[CurrentUser] SecurityUser $me): RedirectResponse
    {
        try {
            $redirect = $this->signIn->begin($id, AttemptPurpose::Link, $me->id(), $this->callback->uri());
        } catch (ProviderRefused $refused) {
            $this->addFlash('error', $this->translator->trans(ProviderSignInController::errorKey($refused)));

            return $this->redirectToRoute(self::ROUTE);
        }
        $this->callback->keep($request->getSession(), $redirect->attempt);

        return $this->redirect($redirect->url);
    }

    /**
     * Asks in a dialog, after the person confirmed it is them, and unlinks on the answer.
     */
    #[Route('/account/linked-accounts/{id}/unlink', name: self::UNLINK_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    #[RequiresReauthentication(RequiresReauthentication::LINKED_ACCOUNT)]
    public function unlink(string $id, Request $request, #[CurrentUser] SecurityUser $me): Response
    {
        $identity = $this->refused(fn (): ExternalIdentity => $this->identities->mine($me->id(), $id));
        $provider = $this->identities->providerName($identity);
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Invalid CSRF token.');
            }
            try {
                $this->identities->unlink($me->id(), $id);
            } catch (ProviderRefused $refused) {
                if (ProviderRefused::LAST_WAY_IN !== $refused->reason()) {
                    throw RefusalKind::NotFound === $refused->kind() ? new NotFoundHttpException($refused->getMessage(), $refused) : new AccessDeniedHttpException($refused->getMessage(), $refused);
                }
                // The only way they sign in: they set a password first.
                $this->addFlash('error', $this->translator->trans('linked_accounts.error.last_way_in'));

                return $this->redirectToRoute(self::ROUTE);
            }
            $this->addFlash('success', $this->translator->trans('linked_accounts.flash.unlinked', ['provider' => $provider]));

            return $this->redirectToRoute(self::ROUTE);
        }

        return $this->render('@Identity/linked_accounts/unlink.html.twig', ['identity' => $identity, 'provider' => $provider]);
    }

    /**
     * @return list<SignInProvider> the providers on, where the person has no account linked yet
     */
    private function linkable(SecurityUser $me): array
    {
        $linked = array_map(static fn (ExternalIdentity $identity): string => $identity->providerId(), $this->identities->of($me->id()));

        return array_values(array_filter($this->providers->enabled(), static fn (SignInProvider $provider): bool => !\in_array($provider->id(), $linked, true)));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ExternalIdentity $identity, WorkingState $working): array
    {
        return [
            'id' => $identity->id(),
            'label' => $this->identities->providerName($identity),
            'secondary' => $identity->emailAtLink(),
            'cells' => $working->display->cells($identity),
            'actions' => [
                ['label' => $this->translator->trans('linked_accounts.action.unlink'), 'href' => $this->generateUrl(self::UNLINK_ROUTE, ['id' => $identity->id()]), 'method' => 'GET', 'dialog' => true],
            ],
        ];
    }

    private function valueOf(ExternalIdentity $identity, string $field): mixed
    {
        return match ($field) {
            SignInProviderLists::PROVIDER => $this->identities->providerName($identity),
            SignInProviderLists::ACCOUNT => $identity->emailAtLink(),
            default => null,
        };
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    private function refused(callable $action): mixed
    {
        try {
            return $action();
        } catch (ProviderRefused $refused) {
            throw RefusalKind::NotFound === $refused->kind() ? new NotFoundHttpException($refused->getMessage(), $refused) : new AccessDeniedHttpException($refused->getMessage(), $refused);
        }
    }
}

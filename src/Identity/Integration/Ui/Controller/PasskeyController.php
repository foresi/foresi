<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Identity\Application\Passkey\ManagePasskeys;
use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\View\PasskeyLists;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Column\PasskeyColumns;
use Foresi\Identity\Integration\Ui\Security\RequiresReauthentication;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The person's passkeys in the security part of their account (ADR 0059): a
 * list with the name, the kind, when each was added and last used. Add passkey
 * opens a dialog from the header, which asks the person to confirm it is them,
 * takes a name and lets the browser create the passkey (GitHub, Google
 * Account). Each passkey's menu renames it, or removes it after the person
 * confirms it is them. Every role has passkeys, guests too.
 */
#[OpenToGuest]
final class PasskeyController extends AbstractController
{
    public const string ROUTE = 'app_account_passkeys';
    public const string NEW_ROUTE = 'app_account_passkeys_new';
    public const string RENAME_ROUTE = 'app_account_passkeys_rename';
    public const string REMOVE_ROUTE = 'app_account_passkeys_remove';
    public const string TOKEN = 'passkeys';
    /** The ceremony begun when the dialog opened, until the browser answers. */
    private const string STATE_KEY = 'identity.passkey_registration';

    /**
     * @param ListTables<WorkingState> $listTable
     */
    public function __construct(
        private readonly ManagePasskeys $passkeys,
        private readonly InstanceClock $clock,
        private readonly TranslatorInterface $translator,
        private readonly PasskeyLists $lists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
    ) {
    }

    #[Route('/account/passkeys', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] SecurityUser $me): Response
    {
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $mine = $this->passkeys->of($me->id());
        $page = $this->listTable->of($slot, $list, PasskeyColumns::LIST, self::ROUTE, 'passkeys', $mine, $this->row(...), $this->valueOf(...), static fn (Passkey $passkey): string => $passkey->name(), $this->translator->trans('passkeys.search'));

        return $this->render('@Identity/passkeys/index.html.twig', [
            'passkeys' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'full' => \count($mine) >= Passkey::MAX_PER_PERSON,
            'max' => Passkey::MAX_PER_PERSON,
        ]);
    }

    /**
     * The name in a dialog; the browser creates the passkey when it is sent
     * (passkey-create controller), and the answer comes with the name.
     */
    #[Route('/account/passkeys/new', name: self::NEW_ROUTE, methods: ['GET', 'POST'])]
    #[RequiresReauthentication(RequiresReauthentication::PASSKEY)]
    public function new(Request $request, #[CurrentUser] SecurityUser $me): Response
    {
        $session = $request->getSession();
        $name = '';
        $error = null;
        $field = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $name = $request->request->getString('name');
            $state = $session->get(self::STATE_KEY);
            $session->remove(self::STATE_KEY);
            try {
                $passkey = $this->passkeys->add($me->id(), \is_string($state) ? $state : '', $request->request->getString('credential'), $name);
                $this->addFlash('success', $this->translator->trans('passkeys.flash.added', ['name' => $passkey->name()]));

                return $this->redirectToRoute(self::ROUTE);
            } catch (PasskeyRefused $refused) {
                $field = $refused->field();
                $error = $this->formError($refused);
            }
        }
        try {
            $challenge = $this->passkeys->begin($me->id());
        } catch (PasskeyRefused $refused) {
            // Full: the dialog says so instead of a form that cannot succeed.
            return $this->render('@Identity/passkeys/full.html.twig', ['max' => Passkey::MAX_PER_PERSON], new Response(status: RefusalKind::Invalid === $refused->kind() ? Response::HTTP_OK : Response::HTTP_NOT_FOUND));
        }
        $session->set(self::STATE_KEY, $challenge->state);

        return $this->render('@Identity/passkeys/new.html.twig', [
            'name' => $name,
            'options' => $challenge->options,
            'nameError' => PasskeyRefused::NAME_FIELD === $field ? $error : null,
            'error' => PasskeyRefused::NAME_FIELD === $field ? null : $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/account/passkeys/{id}/rename', name: self::RENAME_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function rename(string $id, Request $request, #[CurrentUser] SecurityUser $me): Response
    {
        $passkey = $this->mine($me, $id);
        $name = $passkey->name();
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $name = $request->request->getString('name');
            try {
                $this->passkeys->rename($me->id(), $id, $name);
                $this->addFlash('success', $this->translator->trans('passkeys.flash.renamed'));

                return $this->redirectToRoute(self::ROUTE);
            } catch (PasskeyRefused $refused) {
                $error = $this->formError($refused);
            }
        }

        return $this->render('@Identity/passkeys/rename.html.twig', [
            'passkey' => $passkey,
            'name' => $name,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Asks in a dialog, after the person confirmed it is them, and removes on the answer.
     */
    #[Route('/account/passkeys/{id}/remove', name: self::REMOVE_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    #[RequiresReauthentication(RequiresReauthentication::PASSKEY)]
    public function remove(string $id, Request $request, #[CurrentUser] SecurityUser $me): Response
    {
        $passkey = $this->mine($me, $id);
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            try {
                $removed = $this->passkeys->remove($me->id(), $id);
            } catch (PasskeyRefused $refused) {
                if (PasskeyRefused::LAST_WAY_IN !== $refused->reason()) {
                    throw $this->httpError($refused);
                }
                // The only way they sign in: they set a password first.
                $this->addFlash('error', $this->translator->trans('passkeys.error.last_way_in'));

                return $this->redirectToRoute(self::ROUTE);
            }
            $this->addFlash('success', $this->translator->trans('passkeys.flash.removed', ['name' => $removed->name()]));

            return $this->redirectToRoute(self::ROUTE);
        }

        return $this->render('@Identity/passkeys/remove.html.twig', ['passkey' => $passkey]);
    }

    private function mine(SecurityUser $me, string $id): Passkey
    {
        return $this->refused(fn (): Passkey => $this->passkeys->mine($me->id(), $id));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Passkey $passkey, WorkingState $working): array
    {
        return [
            'id' => $passkey->id(),
            'label' => $passkey->name(),
            'secondary' => $passkey->createdAt()->setTimezone($this->clock->timezone())->format($this->translator->trans('format.datetime')),
            'cells' => $working->display->cells($passkey),
            'actions' => [
                ['label' => $this->translator->trans('passkeys.action.rename'), 'href' => $this->generateUrl(self::RENAME_ROUTE, ['id' => $passkey->id()]), 'method' => 'GET', 'dialog' => true],
                ['label' => $this->translator->trans('passkeys.action.remove'), 'href' => $this->generateUrl(self::REMOVE_ROUTE, ['id' => $passkey->id()]), 'method' => 'GET', 'dialog' => true],
            ],
        ];
    }

    /**
     * The value of a field of the list on a passkey, as RowConditions compares it.
     */
    private function valueOf(Passkey $passkey, string $field): mixed
    {
        return match ($field) {
            PasskeyLists::NAME => $passkey->name(),
            PasskeyLists::SYNCED => $passkey->isSynced(),
            default => null,
        };
    }

    private function formError(PasskeyRefused $refused): string
    {
        if (RefusalKind::Invalid !== $refused->kind()) {
            throw $this->httpError($refused);
        }

        return $this->translator->trans('passkeys.error.'.$refused->reason(), ['max' => Passkey::MAX_PER_PERSON, 'length' => Passkey::NAME_MAX_LENGTH]);
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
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
        } catch (PasskeyRefused $refused) {
            throw $this->httpError($refused);
        }
    }

    private function httpError(PasskeyRefused $refused): \Throwable
    {
        return RefusalKind::NotFound === $refused->kind()
            ? new NotFoundHttpException($refused->getMessage(), $refused)
            : new AccessDeniedHttpException($refused->getMessage(), $refused);
    }
}

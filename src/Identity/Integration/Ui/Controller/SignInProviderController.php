<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Controller;

use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\SignInProviderInput;
use Foresi\Identity\Application\View\SignInProviderLists;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Integration\Ui\Column\SignInProviderColumns;
use Foresi\Identity\Integration\Ui\Security\ProviderCallback;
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
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The providers people may sign in with, in the firm's settings, for owners
 * (ADR 0060). Add provider in the header opens a dialog that first asks which
 * provider (Google, Microsoft, any other OpenID Connect provider), then its
 * details, with the address to register at the provider shown to copy. Each
 * provider's menu edits it (name, client ID, a new secret, on or off), turns it
 * on or off behind a confirmation that names whom it leaves without a way in, or removes
 * it with every account linked through it.
 */
final class SignInProviderController extends AbstractController
{
    public const string ROUTE = 'app_sign_in_providers';
    public const string NEW_ROUTE = 'app_sign_in_providers_new';
    public const string EDIT_ROUTE = 'app_sign_in_providers_edit';
    public const string REMOVE_ROUTE = 'app_sign_in_providers_remove';
    public const string TURN_ROUTE = 'app_sign_in_providers_turn';
    public const string TOKEN = 'sign_in_providers';

    /**
     * @param ListTables<WorkingState> $listTable
     */
    public function __construct(
        private readonly ManageSignInProviders $providers,
        private readonly ProviderCallback $callback,
        private readonly TranslatorInterface $translator,
        private readonly SignInProviderLists $lists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
    ) {
    }

    #[Route('/settings/sign-in-providers', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $all = $this->refused(fn (): array => $this->providers->all());
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $page = $this->listTable->of($slot, $list, SignInProviderColumns::LIST, self::ROUTE, 'providers', $all, $this->row(...), $this->valueOf(...), static fn (SignInProvider $provider): string => $provider->name(), $this->translator->trans('providers.search'));

        return $this->render('@Identity/sign_in_providers/index.html.twig', [
            'providers' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'full' => \count($all) >= SignInProvider::MAX,
            'max' => SignInProvider::MAX,
            'callback' => $this->callback->uri(),
        ]);
    }

    /**
     * Without a kind, the choice of provider; with one, its form.
     */
    #[Route('/settings/sign-in-providers/new', name: self::NEW_ROUTE, methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->refused(fn (): array => $this->providers->all());
        $kind = SignInProviderKind::tryFrom($request->query->getString('kind'));
        if (!$kind instanceof SignInProviderKind) {
            return $this->render('@Identity/sign_in_providers/choose.html.twig', ['kinds' => SignInProviderKind::cases()]);
        }
        $values = ['name' => $this->translator->trans('providers.kind.'.$kind->value), 'issuer' => '', 'client_id' => '', 'client_secret' => '', 'enabled' => true, 'trusts_mfa' => false];
        $errors = [];
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = $this->values($request);
            try {
                $provider = $this->providers->add($this->input($kind, $values));
                $this->addFlash('success', $this->translator->trans('providers.flash.added', ['name' => $provider->name()]));

                return $this->redirectToRoute(self::ROUTE);
            } catch (ProviderRefused $refused) {
                [$errors, $error] = $this->formError($refused);
            }
        }

        return $this->render('@Identity/sign_in_providers/form.html.twig', [
            'kind' => $kind,
            'provider' => null,
            'values' => $values,
            'errors' => $errors,
            'error' => $error,
            'callback' => $this->callback->uri(),
        ], new Response(status: [] === $errors && null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/settings/sign-in-providers/{id}/edit', name: self::EDIT_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $provider = $this->refused(fn (): SignInProvider => $this->providers->get($id));
        $values = ['name' => $provider->name(), 'issuer' => $provider->issuer(), 'client_id' => $provider->clientId(), 'client_secret' => '', 'enabled' => $provider->isEnabled(), 'trusts_mfa' => $provider->trustsProviderMfa()];
        $errors = [];
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = ['issuer' => $provider->issuer()] + $this->values($request);
            try {
                $this->providers->change($id, $this->input($provider->kind(), $values));
                $this->addFlash('success', $this->translator->trans('providers.flash.changed'));

                return $this->redirectToRoute(self::ROUTE);
            } catch (ProviderRefused $refused) {
                [$errors, $error] = $this->formError($refused);
            }
        }

        return $this->render('@Identity/sign_in_providers/form.html.twig', [
            'kind' => $provider->kind(),
            'provider' => $provider,
            'values' => $values,
            'errors' => $errors,
            'error' => $error,
            'callback' => $this->callback->uri(),
            'onlyThrough' => $this->providers->onlyThrough($id),
        ], new Response(status: [] === $errors && null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Turns a provider on or off behind a confirmation. Turning it off names the people who
     * sign in only through it: they set a first password with "Forgot password".
     */
    #[Route('/settings/sign-in-providers/{id}/turn/{state}', name: self::TURN_ROUTE, requirements: ['id' => Requirement::UUID, 'state' => 'on|off'], methods: ['GET', 'POST'])]
    public function turn(string $id, string $state, Request $request): Response
    {
        $provider = $this->refused(fn (): SignInProvider => $this->providers->get($id));
        $on = 'on' === $state;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $this->refused(fn (): array => $this->providers->turn($id, $on));
            $this->addFlash('success', $this->translator->trans($on ? 'providers.flash.turned_on' : 'providers.flash.turned_off', ['name' => $provider->name()]));

            return $this->redirectToRoute(self::ROUTE);
        }

        return $this->render('@Identity/sign_in_providers/turn.html.twig', ['provider' => $provider, 'on' => $on, 'people' => $this->providers->onlyThrough($id)]);
    }

    #[Route('/settings/sign-in-providers/{id}/remove', name: self::REMOVE_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function remove(string $id, Request $request): Response
    {
        $provider = $this->refused(fn (): SignInProvider => $this->providers->get($id));
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            try {
                $this->providers->remove($id);
            } catch (ProviderRefused $refused) {
                if (ProviderRefused::ONLY_WAY_IN !== $refused->reason()) {
                    throw $this->httpError($refused);
                }

                return $this->render('@Identity/sign_in_providers/remove.html.twig', ['provider' => $provider, 'people' => $this->providers->onlyThrough($id)], new Response(status: Response::HTTP_CONFLICT));
            }
            $this->addFlash('success', $this->translator->trans('providers.flash.removed', ['name' => $provider->name()]));

            return $this->redirectToRoute(self::ROUTE);
        }

        return $this->render('@Identity/sign_in_providers/remove.html.twig', ['provider' => $provider, 'people' => $this->providers->onlyThrough($id)]);
    }

    /**
     * @return array{name: string, issuer: string, client_id: string, client_secret: string, enabled: bool, trusts_mfa: bool}
     */
    private function values(Request $request): array
    {
        return [
            'name' => $request->request->getString('name'),
            'issuer' => $request->request->getString('issuer'),
            'client_id' => $request->request->getString('client_id'),
            'client_secret' => $request->request->getString('client_secret'),
            'enabled' => $request->request->getBoolean('enabled'),
            'trusts_mfa' => $request->request->getBoolean('trusts_mfa'),
        ];
    }

    /**
     * @param array{name: string, issuer: string, client_id: string, client_secret: string, enabled: bool, trusts_mfa: bool} $values
     */
    private function input(SignInProviderKind $kind, array $values): SignInProviderInput
    {
        return new SignInProviderInput($kind, $values['name'], $values['issuer'], $values['client_id'], $values['client_secret'], $values['enabled'], $values['trusts_mfa']);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SignInProvider $provider, WorkingState $working): array
    {
        return [
            'id' => $provider->id(),
            'label' => $provider->name(),
            'secondary' => $provider->issuer(),
            'cells' => $working->display->cells($provider),
            'actions' => [
                ['label' => $this->translator->trans('providers.action.edit'), 'href' => $this->generateUrl(self::EDIT_ROUTE, ['id' => $provider->id()]), 'method' => 'GET', 'dialog' => true],
                $provider->isEnabled()
                    ? ['label' => $this->translator->trans('providers.action.turn_off'), 'href' => $this->generateUrl(self::TURN_ROUTE, ['id' => $provider->id(), 'state' => 'off']), 'method' => 'GET', 'dialog' => true]
                    : ['label' => $this->translator->trans('providers.action.turn_on'), 'href' => $this->generateUrl(self::TURN_ROUTE, ['id' => $provider->id(), 'state' => 'on']), 'method' => 'GET', 'dialog' => true],
                ['label' => $this->translator->trans('providers.action.remove'), 'href' => $this->generateUrl(self::REMOVE_ROUTE, ['id' => $provider->id()]), 'method' => 'GET', 'dialog' => true],
            ],
        ];
    }

    private function valueOf(SignInProvider $provider, string $field): mixed
    {
        return match ($field) {
            SignInProviderLists::NAME => $provider->name(),
            SignInProviderLists::ENABLED => $provider->isEnabled(),
            default => null,
        };
    }

    /**
     * @return array{0: array<string, string>, 1: ?string} the message of a field, or of the form
     */
    private function formError(ProviderRefused $refused): array
    {
        if (RefusalKind::Invalid !== $refused->kind()) {
            throw $this->httpError($refused);
        }
        $message = $this->translator->trans('providers.error.'.$refused->reason(), ['max' => SignInProvider::MAX, 'why' => $refused->getMessage()]);

        return null === $refused->field() ? [[], $message] : [[$refused->field() => $message], null];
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
        } catch (ProviderRefused $refused) {
            throw $this->httpError($refused);
        }
    }

    private function httpError(ProviderRefused $refused): \Throwable
    {
        return RefusalKind::NotFound === $refused->kind()
            ? new NotFoundHttpException($refused->getMessage(), $refused)
            : new AccessDeniedHttpException($refused->getMessage(), $refused);
    }
}

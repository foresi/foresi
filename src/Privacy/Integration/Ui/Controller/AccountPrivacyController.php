<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Integration\Ui\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Privacy\Application\Export\ExportStore;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\SelfService\OwnUserRequests;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Infrastructure\Api\PrivacyApiController;
use Foresi\Shared\Contract\RefusalKind;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The person's own data in their account, staff and guests alike (ADR 0065):
 * they ask for a copy of it or for its erasure, each in a dialog from the
 * header, see the state and due day of what they asked, and download an
 * export once an owner has reviewed and shared it (GDPR Art. 15(4)). Patterns:
 * GitHub's "Export account data" and Google Takeout's archive kept for days,
 * with the firm's review in between.
 */
#[OpenToGuest]
final class AccountPrivacyController extends AbstractController
{
    public const string ROUTE = 'app_account_privacy';
    public const string NEW_ROUTE = 'app_account_privacy_new';
    public const string DOWNLOAD_ROUTE = 'app_account_privacy_download';
    public const string TOKEN = 'account_privacy';

    public function __construct(
        private readonly OwnUserRequests $own,
        private readonly ExportStore $store,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/account/privacy', name: self::ROUTE, methods: ['GET'])]
    public function index(): Response
    {
        $today = \DateTimeImmutable::createFromInterface($this->clock->now());

        return $this->render('@Privacy/account/index.html.twig', [
            'requests' => array_map(fn (PrivacyRequest $request): array => $this->item($request, $today), $this->refused($this->own->mine(...))),
        ]);
    }

    /**
     * Asking for a copy of one's data or for its erasure: what happens next, and a confirmation. A dialog over the page; the same URL is a page.
     */
    #[Route('/account/privacy/new/{kind}', name: self::NEW_ROUTE, requirements: ['kind' => 'access|erasure'], methods: ['GET', 'POST'])]
    public function new(string $kind, Request $request): Response
    {
        $this->refused($this->own->mine(...));
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Invalid CSRF token.');
            }
            try {
                $filed = $this->own->file($kind);
                $this->addFlash('success', $this->translator->trans('privacy.account.flash.'.$kind, ['due' => $filed->dueOn()->format($this->translator->trans('format.date'))]));

                return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
            } catch (PrivacyRefused $refused) {
                if (RefusalKind::Forbidden === $refused->kind()) {
                    throw new AccessDeniedHttpException($refused->getMessage(), $refused);
                }
                $error = $this->translator->trans('privacy.account.refused.'.$refused->reason());
            }
        }

        return $this->render('@Privacy/account/new.html.twig', ['kind' => $kind, 'error' => $error], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/account/privacy/{id}/export', name: self::DOWNLOAD_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function download(string $id): BinaryFileResponse
    {
        try {
            $request = $this->own->shared($id);
        } catch (PrivacyRefused $refused) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
        $key = $request->exportFileKey();
        $path = null === $key ? null : $this->store->path($key);
        if (null === $path) {
            throw new NotFoundHttpException('The export is no longer there.');
        }

        return PrivacyApiController::download($path, $request->id(), $request->receivedOn());
    }

    /**
     * @return array<string, mixed>
     */
    private function item(PrivacyRequest $request, \DateTimeImmutable $today): array
    {
        $format = $this->translator->trans('format.date');
        $state = match (true) {
            !$request->isOpen() => 'closed',
            RequestKind::Erasure === $request->kind() && $request->erasedAt() instanceof \DateTimeImmutable => 'erased',
            $request->isExportShared() => 'shared',
            default => 'open',
        };

        return [
            'id' => $request->id(),
            'kind' => $request->kind()->value,
            'state' => $state,
            'tone' => match ($state) {
                'shared', 'erased' => 'green',
                'closed' => 'gray',
                default => $request->isOverdue($today) ? 'red' : 'amber',
            },
            'received' => $request->receivedOn()->format($format),
            'due' => $request->isOpen() ? $request->dueOn()->format($format) : null,
            'closed' => $request->closedAt()?->format($format),
            'note' => $request->closingNote(),
            'download' => $request->isExportShared() ? $this->generateUrl(self::DOWNLOAD_ROUTE, ['id' => $request->id()]) : null,
            'expires' => $request->isExportShared() ? $request->exportExpiresAt()?->format($this->translator->trans('format.datetime')) : null,
        ];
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
        } catch (PrivacyRefused $refused) {
            throw new AccessDeniedHttpException($refused->getMessage(), $refused);
        }
    }
}

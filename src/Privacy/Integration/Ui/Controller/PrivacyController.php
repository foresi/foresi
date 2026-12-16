<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Integration\Ui\Controller;

use Foresi\Identity\Application\People;
use Foresi\Identity\Application\Person;
use Foresi\Identity\Contract\PersonContactPicker;
use Foresi\Privacy\Application\Api\CloseRequestInput;
use Foresi\Privacy\Application\Api\ExtendRequestInput;
use Foresi\Privacy\Application\Api\RecordRequestInput;
use Foresi\Privacy\Application\Api\ShareExportInput;
use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Application\Export\ExportStore;
use Foresi\Privacy\Application\PrivacyAccess;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Application\RequestView;
use Foresi\Privacy\Application\RequestWrites;
use Foresi\Privacy\Domain\Deadline;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Privacy\Infrastructure\Api\PrivacyApiController;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Privacy, for the owners (ADR 0058): the requests of people about
 * their data, open by due day and closed, the last closed first. New opens in
 * a dialog over the list; a request's page says what every module keeps about
 * the person and has its actions in its header: generate and download the
 * export, extend the deadline and close the request, the last two in dialogs.
 */
final class PrivacyController extends AbstractController
{
    public const string ROUTE = 'privacy_settings';
    public const string TOKEN = 'privacy_request';
    public const string CLOSED = 'closed';

    public function __construct(
        private readonly RequestReads $reads,
        private readonly RequestWrites $writes,
        private readonly Erasures $erasures,
        private readonly PrivacyAccess $access,
        private readonly ExportStore $store,
        private readonly People $people,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly ?PersonContactPicker $contactPicker = null,
    ) {
    }

    #[Route('/settings/privacy', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessOwner();
        $closed = self::CLOSED === $request->query->getString('view');
        $open = $this->reads->list(RequestState::Open);
        $requests = $closed ? $this->reads->list(RequestState::Closed) : $open;

        return $this->render('@Privacy/settings/index.html.twig', [
            'closed' => $closed,
            'openCount' => \count($open),
            'columns' => $this->columns($closed),
            'rows' => array_map(fn (RequestView $view): array => $this->row($view, $closed), $requests),
        ]);
    }

    #[Route('/settings/privacy/new', name: 'privacy_request_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessOwner();
        $values = ['kind' => RequestKind::Access->value, 'userId' => '', 'receivedOn' => $this->today()->format('Y-m-d')];
        if ($this->contactPicker instanceof PersonContactPicker) {
            $values += ['contactId' => '', 'contactQuery' => ''];
        }
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            foreach (array_keys($values) as $field) {
                $values[$field] = trim($request->request->getString($field));
            }
            try {
                $recorded = $this->writes->record(new RecordRequestInput($values['kind'], $values['contactId'] ?? null, $values['userId'], $values['receivedOn']));
                $this->addFlash('success', $this->translator->trans('privacy.flash.recorded'));

                return $this->redirectToRoute('privacy_request', ['id' => $recorded->id()], Response::HTTP_SEE_OTHER);
            } catch (PrivacyRefused $refused) {
                $field = match ($refused->field()) {
                    'kind' => 'kind',
                    'receivedOn' => 'receivedOn',
                    'userId' => 'userId',
                    'partyId' => $this->contactPicker instanceof PersonContactPicker ? 'contact' : 'userId',
                    default => 'form',
                };
                $errors[$field] = $this->translator->trans('privacy.refused.'.$refused->reason());
            }
        }

        return $this->render('@Privacy/settings/new.html.twig', [
            'values' => $values,
            'errors' => $errors,
            'kinds' => $this->kinds(),
            'users' => ['' => $this->translator->trans('privacy.field.user_none')] + array_column(array_map(static fn (Person $person): array => ['id' => $person->userId, 'label' => $person->name.' ('.$person->email.')'], $this->people->all()), 'label', 'id'),
            'contactSearch' => $this->contactPicker?->searchUrl(),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/settings/privacy/{id}', name: 'privacy_request', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        $view = $this->view($id, true);

        return $this->render('@Privacy/settings/show.html.twig', [
            'view' => $view,
            'request' => $view->request,
            'details' => $this->details($view),
            'generating' => ExportState::Generating === $view->request->exportState(),
            'ready' => ExportState::Ready === $view->request->exportState(),
            'shareable' => ExportState::Ready === $view->request->exportState() && null !== $view->request->userId() && !$view->request->isExportShared(),
            'extendable' => $view->request->isOpen() && $view->request->extensionMonths() < Deadline::MAX_EXTENSION,
            'exportDays' => PrivacyRequest::EXPORT_DAYS,
            'erasable' => $view->request->isOpen() && RequestKind::Erasure === $view->request->kind() && !$view->request->erasedAt() instanceof \DateTimeImmutable,
            'erasure' => $view->request->erasedAt() instanceof \DateTimeImmutable ? $this->erasures->plan($id) : null,
        ]);
    }

    /**
     * What erasing the person's data does, module by module, rehearsed and
     * rolled back; confirming it erases. A dialog over the request; the same
     * URL is a page.
     */
    #[Route('/settings/privacy/{id}/erasure', name: 'privacy_request_erasure', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function erasure(string $id, Request $request): Response
    {
        $view = $this->openView($id);
        if ($view->request->erasedAt() instanceof \DateTimeImmutable) {
            return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            if (!$request->request->getBoolean('confirm')) {
                $errors['form'] = $this->translator->trans('privacy.refused.confirm_required');
            } else {
                try {
                    $this->erasures->erase($id, array_values(array_filter($request->request->all('delete'), \is_string(...))));
                    $this->addFlash('success', $this->translator->trans('privacy.flash.erased'));

                    return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
                } catch (PrivacyRefused $refused) {
                    $this->notFoundIfUnknown($refused);
                    $errors['form'] = $this->translator->trans('privacy.refused.'.$refused->reason());
                }
            }
        }
        try {
            $plan = $this->erasures->plan($id);
        } catch (PrivacyRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('privacy.refused.'.$refused->reason()));

            return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('@Privacy/settings/erasure.html.twig', [
            'request' => $view->request,
            'plan' => $plan,
            'errors' => $errors,
            'chosen' => $request->isMethod('POST') ? $request->request->all('delete') : [],
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Starts the export in the background; the page says when it is ready.
     */
    #[Route('/settings/privacy/{id}/export', name: 'privacy_request_export', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function export(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $this->checkToken($request);
        try {
            $this->writes->startExport(new StartExportInput($id));
            $this->addFlash('success', $this->translator->trans('privacy.flash.export_started'));
        } catch (PrivacyRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('privacy.refused.'.$refused->reason()));
        }

        return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * Lets the person download the ready export from their profile, once the owner has reviewed it (GDPR Art. 15(4)).
     */
    #[Route('/settings/privacy/{id}/export/share', name: 'privacy_request_share', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function share(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $this->checkToken($request);
        try {
            $this->writes->shareExport(new ShareExportInput($id));
            $this->addFlash('success', $this->translator->trans('privacy.flash.shared'));
        } catch (PrivacyRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('privacy.refused.'.$refused->reason()));
        }

        return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/settings/privacy/{id}/export', name: 'privacy_request_download', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function download(string $id): BinaryFileResponse
    {
        $request = $this->view($id, false)->request;
        $key = $request->exportFileKey();
        $path = ExportState::Ready === $request->exportState() && null !== $key ? $this->store->path($key) : null;
        if (null === $path) {
            throw new NotFoundHttpException('The export of this request is not ready.');
        }

        return PrivacyApiController::download($path, $request->id(), $request->receivedOn());
    }

    #[Route('/settings/privacy/{id}/extend', name: 'privacy_request_extend', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function extend(string $id, Request $request): Response
    {
        $view = $this->openView($id);
        $left = Deadline::MAX_EXTENSION - $view->request->extensionMonths();
        $values = ['months' => '1', 'reason' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = ['months' => $request->request->getString('months'), 'reason' => trim($request->request->getString('reason'))];
            try {
                $this->writes->extend(new ExtendRequestInput($id, (int) $values['months'], $values['reason']));
                $this->addFlash('success', $this->translator->trans('privacy.flash.extended'));

                return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (PrivacyRefused $refused) {
                $this->notFoundIfUnknown($refused);
                $errors['reason' === $refused->field() ? 'reason' : ('months' === $refused->field() ? 'months' : 'form')] = $this->translator->trans('privacy.refused.'.$refused->reason());
            }
        }
        $months = [];
        for ($month = 1; $month <= max(1, $left); ++$month) {
            $months[(string) $month] = $this->translator->trans('privacy.extend.months', ['count' => $month, 'due' => Deadline::of($view->request->receivedOn(), $view->request->extensionMonths() + $month)->format($this->dateFormat())]);
        }

        return $this->render('@Privacy/settings/extend.html.twig', [
            'request' => $view->request,
            'values' => $values,
            'errors' => $errors,
            'months' => $months,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/settings/privacy/{id}/close', name: 'privacy_request_close', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function close(string $id, Request $request): Response
    {
        $view = $this->openView($id);
        $values = ['note' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = ['note' => trim($request->request->getString('note'))];
            try {
                $this->writes->close(new CloseRequestInput($id, $values['note']));
                $this->addFlash('success', $this->translator->trans('privacy.flash.closed'));

                return $this->redirectToRoute('privacy_request', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (PrivacyRefused $refused) {
                $this->notFoundIfUnknown($refused);
                $errors['form'] = $this->translator->trans('privacy.refused.'.$refused->reason());
            }
        }

        return $this->render('@Privacy/settings/close.html.twig', [
            'request' => $view->request,
            'values' => $values,
            'errors' => $errors,
            'max' => PrivacyRequest::MAX_NOTE,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function columns(bool $closed): array
    {
        $columns = [
            ['key' => 'subject', 'label' => $this->translator->trans('privacy.column.subject'), 'truncate' => true],
            ['key' => 'kind', 'label' => $this->translator->trans('privacy.column.kind')],
            ['key' => 'received', 'label' => $this->translator->trans('privacy.column.received'), 'phone' => false],
            ['key' => 'due', 'label' => $this->translator->trans('privacy.column.due')],
            ['key' => 'export', 'label' => $this->translator->trans('privacy.column.export'), 'phone' => false],
        ];
        if ($closed) {
            $columns[3] = ['key' => 'closed', 'label' => $this->translator->trans('privacy.column.closed')];
        }

        return $columns;
    }

    /**
     * @return array<string, mixed> a row of Ui:DataTable
     */
    private function row(RequestView $view, bool $closed): array
    {
        $request = $view->request;
        $format = $this->dateFormat();
        $cells = [
            'subject' => $view->subjectName ?? $this->translator->trans('privacy.subject.unknown'),
            'kind' => $this->translator->trans('privacy.kind_label.'.$request->kind()->value),
            'received' => $request->receivedOn()->format($format),
            'export' => ExportState::None === $request->exportState() ? '' : ['text' => $this->translator->trans('privacy.export.state.'.$request->exportState()->value), 'tone' => $this->exportTone($request->exportState())],
        ];
        if ($closed) {
            $cells['closed'] = $request->closedAt()?->format($format) ?? '';
        } else {
            $cells['due'] = $view->overdue ? ['text' => $request->dueOn()->format($format), 'tone' => 'red', 'hint' => $this->translator->trans('privacy.overdue')] : $request->dueOn()->format($format);
        }

        return ['id' => $request->id(), 'label' => $cells['subject'], 'href' => $this->generateUrl('privacy_request', ['id' => $request->id()]), 'opens' => 'page', 'cells' => $cells];
    }

    /**
     * @return list<array{label: string, value: mixed}>
     */
    private function details(RequestView $view): array
    {
        $request = $view->request;
        $format = $this->dateFormat();
        $details = [
            ['label' => $this->translator->trans('privacy.column.kind'), 'value' => $this->translator->trans('privacy.kind_label.'.$request->kind()->value)],
            ['label' => $this->translator->trans('privacy.field.state'), 'value' => ['label' => $this->translator->trans('privacy.state.'.$request->state()->value), 'tone' => $request->isOpen() ? ($view->overdue ? 'red' : 'amber') : 'green']],
            ['label' => $this->translator->trans('privacy.column.received'), 'value' => $request->receivedOn()->format($format)],
            ['label' => $this->translator->trans('privacy.column.due'), 'value' => $request->dueOn()->format($format), 'note' => $view->overdue ? $this->translator->trans('privacy.overdue') : null],
        ];
        if ($request->extensionMonths() > 0) {
            $details[] = ['label' => $this->translator->trans('privacy.field.extension'), 'value' => $this->translator->trans('privacy.extension', ['count' => $request->extensionMonths()]), 'note' => $request->extensionReason()];
        }
        if ($request->isFiledByPerson()) {
            $details[] = ['label' => $this->translator->trans('privacy.field.filed'), 'value' => $this->translator->trans('privacy.filed_by_person')];
        }
        $details[] = ['label' => $this->translator->trans('privacy.field.handled_by'), 'value' => $view->handlerName];
        if (!$request->isOpen()) {
            $details[] = ['label' => $this->translator->trans('privacy.column.closed'), 'value' => $request->closedAt()?->format($format), 'note' => $request->closingNote()];
        }

        return $details;
    }

    private function exportTone(ExportState $state): string
    {
        return match ($state) {
            ExportState::Ready => 'green',
            ExportState::Failed => 'red',
            default => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    private function kinds(): array
    {
        $kinds = [];
        foreach (RequestKind::cases() as $kind) {
            $kinds[$kind->value] = $this->translator->trans('privacy.kind_label.'.$kind->value);
        }

        return $kinds;
    }

    private function view(string $id, bool $found): RequestView
    {
        $this->denyUnlessOwner();
        try {
            return $this->reads->one($id, $found);
        } catch (PrivacyRefused $refused) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
    }

    private function openView(string $id): RequestView
    {
        $view = $this->view($id, false);
        if (!$view->request->isOpen()) {
            throw new NotFoundHttpException('The request is closed.');
        }

        return $view;
    }

    private function notFoundIfUnknown(PrivacyRefused $refused): void
    {
        if ('not_found' === $refused->reason()) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->access->isOwner()) {
            throw new AccessDeniedHttpException('Only the owners of the firm handle the requests of people about their data.');
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function dateFormat(): string
    {
        return $this->translator->trans('format.date');
    }

    private function today(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}

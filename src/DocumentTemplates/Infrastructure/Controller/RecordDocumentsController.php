<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Infrastructure\Controller;

use Foresi\DocumentTemplates\Application\DocumentFilter;
use Foresi\DocumentTemplates\Application\DocumentsAccess;
use Foresi\DocumentTemplates\Application\DocumentsRefused;
use Foresi\DocumentTemplates\Application\DocumentsStore;
use Foresi\DocumentTemplates\Application\View\RecordDocumentLists;
use Foresi\DocumentTemplates\Contract\RecordDocuments;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Infrastructure\Column\RecordDocumentColumns;
use Foresi\DocumentTemplates\Infrastructure\Column\RecordDocumentRow;
use Foresi\DocumentTemplates\Infrastructure\Screen\DocumentScreen;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\Opens;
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
 * The documents of one record as a fragment of another module's screen, such
 * as the Documents tab of a contact, the way Pipedrive lists a deal's documents
 * on its Documents tab: each with its type and status, opening the document,
 * and "New document" with the record's link filled in.
 *
 * The documents are a list with views (docs/design/list-pages.md, rule 10), one
 * list for every record. Loaded by a Turbo frame (the request names it in its
 * Turbo-Frame header, as Contacts\Contract\ContactTabs::FRAME does), the answer
 * is that frame alone; without one the same address is a page of its own. The
 * list sits in a frame of its own (FRAME), so its tabs, search, filters and
 * settings load in place inside the other module's screen.
 */
final class RecordDocumentsController extends AbstractController
{
    /** The most documents the fragment lists, newest first. */
    private const int SHOWN = DocumentFilter::MAX_LIMIT;
    /** The frame the list loads its own steps in. */
    public const string FRAME = 'record-documents';

    public function __construct(
        private readonly DocumentsAccess $access,
        private readonly DocumentsStore $store,
        private readonly DocumentScreen $screen,
        private readonly RecordDocumentLists $lists,
        /** @var ListTables<WorkingState> */
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/documents/for/{kind}/{id}', name: RecordDocuments::ROUTE, requirements: ['kind' => '[a-z0-9_-]{1,40}', 'id' => Requirement::UUID], methods: ['GET'])]
    public function forRecord(string $kind, string $id, Request $request): Response
    {
        try {
            $this->access->denyUnlessStaff();
        } catch (DocumentsRefused) {
            throw new AccessDeniedHttpException();
        }
        // A record kind is a lowercase identifier, as RecordLink names it.
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $kind)) {
            throw new NotFoundHttpException();
        }
        $parameters = ['kind' => $kind, 'id' => $id];
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        // The builder's rows (spec D11) become the list's working filter, in the record's address.
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(RecordDocuments::ROUTE, $parameters + $built, Response::HTTP_SEE_OTHER);
        }
        $types = $this->screen->typeNames();
        $records = array_map(fn (Document $document): RecordDocumentRow => new RecordDocumentRow($document, $types[$document->typeId()] ?? '', $this->screen->status($document->status()), $this->screen->day($document->createdAt())), $this->store->documents(new DocumentFilter(linkKind: $kind, linkId: $id, limit: self::SHOWN)));
        $row = fn (RecordDocumentRow $record, WorkingState $working): array => [
            'id' => $record->document->id(),
            // A document is a medium record: it opens in the side sheet over the screen (docs/design/overlays.md).
            'href' => $this->generateUrl(DocumentController::SHOW_ROUTE, ['id' => $record->document->id()]),
            'opens' => Opens::SHEET,
            'label' => $record->document->title(),
            'secondary' => $record->status['label'],
            'cells' => $working->display->cells($record),
        ];
        $valueOf = static fn (RecordDocumentRow $record, string $field): mixed => match ($field) {
            RecordDocumentLists::TITLE => $record->document->title(),
            RecordDocumentLists::TYPE => $record->type,
            RecordDocumentLists::STATUS => $record->document->status()->value,
            default => null,
        };
        $page = $this->listTable->of($slot, $list, RecordDocumentColumns::LIST, RecordDocuments::ROUTE, 'record-documents', $records, $row, $valueOf, static fn (RecordDocumentRow $record): string => $record->document->title().' '.$record->type, $this->translator->trans('document_templates.record.search'), parameters: $parameters);
        $frame = $request->headers->get('Turbo-Frame');

        return $this->render('@DocumentTemplates/for_record.html.twig', [
            'frame' => \is_string($frame) && 1 === preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $frame) ? $frame : null,
            'listFrame' => self::FRAME,
            'kind' => $kind,
            'id' => $id,
            'count' => \count($records),
            'documents' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
        ]);
    }
}

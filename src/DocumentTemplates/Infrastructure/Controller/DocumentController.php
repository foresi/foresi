<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Infrastructure\Controller;

use Foresi\DocumentTemplates\Application\Api\AddSignerInput;
use Foresi\DocumentTemplates\Application\Api\CancelDocumentInput;
use Foresi\DocumentTemplates\Application\Api\CreateDocumentInput;
use Foresi\DocumentTemplates\Application\Api\GenerateDocumentAgainInput;
use Foresi\DocumentTemplates\Application\Api\GenerateDocumentInput;
use Foresi\DocumentTemplates\Application\Api\MarkDocumentSentInput;
use Foresi\DocumentTemplates\Application\Api\MarkSignerSignedInput;
use Foresi\DocumentTemplates\Application\Api\RemoveSignerInput;
use Foresi\DocumentTemplates\Application\Api\RestoreDocumentInput;
use Foresi\DocumentTemplates\Application\Api\TrashDocumentInput;
use Foresi\DocumentTemplates\Application\Api\UpdateSignerInput;
use Foresi\DocumentTemplates\Application\DocumentQueries;
use Foresi\DocumentTemplates\Application\DocumentsAccess;
use Foresi\DocumentTemplates\Application\DocumentsRefused;
use Foresi\DocumentTemplates\Application\DocumentsStore;
use Foresi\DocumentTemplates\Application\DocumentVariables;
use Foresi\DocumentTemplates\Application\DocumentWrites;
use Foresi\DocumentTemplates\Application\LinkTargets;
use Foresi\DocumentTemplates\Application\View\DocumentLists;
use Foresi\DocumentTemplates\Contract\RecordLink;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\DocumentStatus;
use Foresi\DocumentTemplates\Domain\DocumentType;
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\DocumentTemplates\Domain\SignerSide;
use Foresi\DocumentTemplates\Infrastructure\Column\DocumentColumns;
use Foresi\DocumentTemplates\Infrastructure\Screen\DocumentScreen;
use Foresi\DocumentTemplates\Infrastructure\Screen\TemplatePreview;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Documents under Sales: the list of every document with its views, "New document" in a dialog that another module opens with a link
 * filled in, and one document as a record (the side sheet over the list, a
 * page at its address). Its header carries what its status allows next, as
 * PandaDoc and DocuSign move a document from draft to sent to completed:
 * Generate, Mark sent, Upload signed copy, mark a signer signed, Cancel and
 * Generate again; a cancelled one goes to the trash, with Undo in the message,
 * and comes back with Restore, as deals do. The list has views, search, filters
 * and columns, and a trash view. Its signers are grouped by their order, as DocuSign shows a
 * routing order, and are added, changed and removed in dialogs. Only the
 * owners and members of the organisation see them.
 */
final class DocumentController extends AbstractController
{
    public const string TOKEN = 'documents';
    public const string LIST_ROUTE = 'app_documents';
    public const string SHOW_ROUTE = 'app_document';
    public const string NEW_ROUTE = 'app_document_new';
    public const string UNDO_FLASH = 'documents_undo';

    /** The most documents a list shows; the filters narrow it. */
    private const int SHOWN = 200;

    public function __construct(
        private readonly DocumentsAccess $access,
        private readonly DocumentsStore $store,
        private readonly DocumentWrites $writes,
        private readonly DocumentVariables $variables,
        private readonly LinkTargets $targets,
        private readonly DocumentScreen $screen,
        private readonly DocumentLists $lists,
        private readonly DocumentQueries $queries,
        /** @var ListTables<WorkingState> */
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
        private readonly TemplatePreview $preview,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/documents', name: self::LIST_ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessStaff();
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        // The builder's rows (spec D11), or the quick filters of an address before the list had views, become its working filter.
        $built = $this->listTable->built($slot, $list) ?? $this->formerQuery($request->query);
        if (null !== $built) {
            return $this->redirectToRoute(self::LIST_ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $more = false;
        $records = function (ViewFilter $filter, string $text) use (&$more): array {
            $documents = $this->queries->index($filter, $text, self::SHOWN + 1);
            $more = \count($documents) > self::SHOWN;

            return $this->screen->rows(\array_slice($documents, 0, self::SHOWN));
        };
        $page = $this->listTable->of($slot, $list, DocumentColumns::LIST, self::LIST_ROUTE, 'documents', $records, $this->screen->row(...), null, null, $this->translator->trans('document_templates.list.search_label'));

        return $this->render('@DocumentTemplates/index.html.twig', [
            'documents' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, $this->references(), pinned: $page->pinned, slot: $slot)),
            'more' => $more,
            'hasTypes' => [] !== $this->screen->typeOptions(),
        ]);
    }

    /**
     * The types the type filter offers, archived ones too.
     */
    #[Route('/documents/type-choices', name: 'app_document_type_choices', methods: ['GET'])]
    public function typeChoices(Request $request): JsonResponse
    {
        $this->denyUnlessStaff();
        $text = mb_strtolower(trim($request->query->getString('q')));
        $results = [];
        foreach ($this->screen->typeNames() as $id => $name) {
            if ('' === $text || str_contains(mb_strtolower($name), $text)) {
                $results[] = ['id' => $id, 'label' => $name];
            }
        }

        return $this->json(['results' => $results]);
    }

    /**
     * Where the filter of the types looks them up, and the name of the one it holds.
     *
     * @return array<string, array{url: string, name: \Closure(string): ?string}>
     */
    private function references(): array
    {
        return [DocumentLists::SOURCE_TYPE => ['url' => $this->generateUrl('app_document_type_choices'), 'name' => fn (string $id): ?string => $this->screen->typeNames()[$id] ?? null]];
    }

    /**
     * The list's address for the quick filters it had before it kept views (?type=&status=), so a
     * kept link still narrows it; null for an address without them.
     *
     * @param InputBag<string> $input
     *
     * @return array<array-key, mixed>|null
     */
    private function formerQuery(InputBag $input): ?array
    {
        if (!$input->has('type') && !$input->has('status')) {
            return null;
        }
        $type = $input->getString('type');
        $status = $input->getString('status');
        $kept = array_diff_key($input->all(), ['type' => true, 'status' => true]);
        if ('trashed' === $status && '' === $type) {
            return $kept + ['view' => DocumentLists::TRASH];
        }
        $conditions = array_filter([
            isset($this->screen->typeNames()[$type]) ? new Condition(DocumentLists::TYPE, 'is', $type) : null,
            DocumentStatus::tryFrom($status) instanceof DocumentStatus ? new Condition(DocumentLists::STATUS, 'is', $status) : null,
            'trashed' === $status ? new Condition(DocumentLists::TRASHED, 'is', true) : null,
        ]);

        return $kept + ([] === $conditions ? [] : [WorkingFilter::PARAM => WorkingFilter::encode(ViewFilter::all(...$conditions))]);
    }

    /**
     * A new document in a dialog: its type, a template of that type, its
     * title, and the link of the record it was opened from
     * (?link_kind=contact&link_id=...), shown and sent along. Further records
     * come as links[]=kind:id, repeated (a deal and its client); a malformed
     * or repeated one is left out.
     */
    #[Route('/documents/new', name: self::NEW_ROUTE, methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessStaff();
        $source = $request->isMethod('POST') ? $request->request : $request->query;
        [$link, $more] = $this->links($source);
        if (!$request->isMethod('POST')) {
            $typeId = $request->query->getString('type');
            $types = $this->screen->typeOptions();
            $typeId = isset($types[$typeId]) ? $typeId : (array_key_first($types) ?? '');

            return $this->newForm($link, $more, ['typeId' => $typeId, 'templateId' => $this->screen->firstTemplate('' === $typeId ? null : $typeId)?->id() ?? '', 'title' => ''], [], Response::HTTP_OK);
        }

        $this->checkToken($request);
        $values = ['typeId' => trim($request->request->getString('typeId')), 'templateId' => trim($request->request->getString('templateId')), 'title' => trim($request->request->getString('title'))];
        try {
            $document = $this->writes->create(new CreateDocumentInput($values['typeId'], $values['templateId'], $values['title'], array_map(static fn (RecordLink $link): array => ['kind' => $link->kind, 'id' => $link->id], array_values(array_filter([$link, ...$more])))));
        } catch (DocumentsRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->newForm($link, $more, $values, $this->errors($refused, ['typeId', 'templateId', 'title', 'links'], 'title'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('document_templates.flash.created', ['title' => $document->title()]));

        return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $document->id()]);
    }

    #[Route('/documents/{id}', name: self::SHOW_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        $this->denyUnlessStaff();
        $document = $this->document($id);
        $type = $this->store->type($document->typeId());
        $draftPreview = null;
        if ($document->status()->isDraft()) {
            $version = $this->store->latestVersion($document->templateId());
            if ($version instanceof \Foresi\DocumentTemplates\Domain\TemplateVersion) {
                $links = array_map(static fn (DocumentLink $link): RecordLink => new RecordLink($link->kind(), $link->targetId()), $this->store->links($document));
                $draftPreview = $this->preview->preview($version->body(), $this->variables->printable($this->variables->values($links), preview: true), $version->page());
            }
        }

        return $this->render('@DocumentTemplates/show.html.twig', [
            'document' => $document,
            'status' => $this->screen->status($document->status()),
            'details' => $this->screen->details($document),
            'links' => $this->screen->links($document),
            'signing' => $type instanceof DocumentType && $type->needsSigning(),
            'groups' => $this->screen->signerGroups($document),
            'pending' => $this->screen->pendingSigners($document),
            'draftPreview' => $draftPreview,
            'final' => $document->status()->isFinal(),
            'trashed' => $document->isTrashed(),
            'signable' => \in_array($document->status(), [DocumentStatus::Ready, DocumentStatus::OutForSignature], true),
        ]);
    }

    #[Route('/documents/{id}/generate', name: 'app_document_generate', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function generate(string $id, Request $request): RedirectResponse
    {
        return $this->act($id, $request, fn (): mixed => $this->writes->generate(new GenerateDocumentInput($id)), 'document_templates.flash.generated');
    }

    #[Route('/documents/{id}/send', name: 'app_document_send', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function send(string $id, Request $request): RedirectResponse
    {
        return $this->act($id, $request, fn (): mixed => $this->writes->markSent(new MarkDocumentSentInput($id)), 'document_templates.flash.sent');
    }

    #[Route('/documents/{id}/cancel', name: 'app_document_cancel', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function cancel(string $id, Request $request): RedirectResponse
    {
        return $this->act($id, $request, fn (): mixed => $this->writes->cancel(new CancelDocumentInput($id)), 'document_templates.flash.cancelled');
    }

    /**
     * A cancelled document goes to the trash, and the list says so with Undo, as deals do.
     */
    #[Route('/documents/{id}/trash', name: 'app_document_trash', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function trash(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request);
        $this->document($id);
        try {
            $document = $this->writes->trash(new TrashDocumentInput($id));
        } catch (DocumentsRefused $refused) {
            $this->refused($refused);

            return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $id]);
        }
        $this->addFlash(self::UNDO_FLASH, [
            'message' => $this->translator->trans('document_templates.flash.trashed', ['title' => $document->title()]),
            'label' => $this->translator->trans('document_templates.action.undo'),
            'href' => $this->generateUrl('app_document_restore', ['id' => $id]),
            'token' => self::TOKEN,
        ]);

        return $this->redirectToRoute(self::LIST_ROUTE, status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/documents/{id}/restore', name: 'app_document_restore', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function restore(string $id, Request $request): RedirectResponse
    {
        return $this->act($id, $request, fn (): mixed => $this->writes->restore(new RestoreDocumentInput($id)), 'document_templates.flash.restored');
    }

    /**
     * A completed, declined or cancelled document again, as a new draft with
     * the same type, links and signers and the latest template version.
     */
    #[Route('/documents/{id}/again', name: 'app_document_again', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function again(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request);
        $this->document($id);
        try {
            $copy = $this->writes->generateAgain(new GenerateDocumentAgainInput($id));
        } catch (DocumentsRefused $refused) {
            $this->refused($refused);

            return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $id]);
        }
        $this->addFlash('success', $this->translator->trans('document_templates.flash.again'));

        return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $copy->id()]);
    }

    /**
     * The signed copy, a PDF chosen in a small dialog. From a ready document
     * it also means the document went out for signature.
     */
    #[Route('/documents/{id}/signed-copy', name: 'app_document_signed_copy', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function signedCopy(string $id, Request $request): Response
    {
        $this->denyUnlessStaff();
        $document = $this->document($id);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $file = $request->files->get('file');
            try {
                if (!$file instanceof UploadedFile || !$file->isValid()) {
                    throw DocumentsRefused::invalid('file_invalid', 'file', 'Choose the signed PDF.');
                }
                $this->writes->attachSignedFile($id, $file->getClientOriginalName(), $file->getPathname());
                $this->addFlash('success', $this->translator->trans('document_templates.flash.signed_copy'));

                return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $id]);
            } catch (DocumentsRefused $refused) {
                $this->denyIfForbidden($refused);
                $errors = $this->errors($refused, ['file'], 'file');
            }
        }

        return $this->render('@DocumentTemplates/signed_copy.html.twig', ['document' => $document, 'errors' => $errors], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/documents/{id}/signers/new', name: 'app_document_signer_new', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function newSigner(string $id, Request $request): Response
    {
        $this->denyUnlessStaff();
        $document = $this->document($id);
        $groups = $this->screen->signerGroups($document);
        // A new signer signs after the last order by default, as a sequential step.
        $values = ['name' => '', 'email' => '', 'side' => SignerSide::Theirs->value, 'order' => (string) ([] === $groups ? 1 : min(99, $groups[\count($groups) - 1]['order'] + 1))];

        return $this->signerForm($request, $document, null, $values);
    }

    #[Route('/documents/{id}/signers/{signerId}/edit', name: 'app_document_signer_edit', requirements: ['id' => Requirement::UUID, 'signerId' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function editSigner(string $id, string $signerId, Request $request): Response
    {
        $this->denyUnlessStaff();
        $document = $this->document($id);
        $signer = $this->store->signer($document, $signerId) ?? throw new NotFoundHttpException();

        return $this->signerForm($request, $document, $signer, ['name' => $signer->name(), 'email' => $signer->email() ?? '', 'side' => $signer->side()->value, 'order' => (string) $signer->order()]);
    }

    #[Route('/documents/{id}/signers/{signerId}/remove', name: 'app_document_signer_remove', requirements: ['id' => Requirement::UUID, 'signerId' => Requirement::UUID], methods: ['POST'])]
    public function removeSigner(string $id, string $signerId, Request $request): RedirectResponse
    {
        return $this->act($id, $request, fn (): mixed => $this->writes->removeSigner(new RemoveSignerInput($id, $signerId)), 'document_templates.flash.signer_removed');
    }

    #[Route('/documents/{id}/signers/{signerId}/signed', name: 'app_document_signer_signed', requirements: ['id' => Requirement::UUID, 'signerId' => Requirement::UUID], methods: ['POST'])]
    public function markSigned(string $id, string $signerId, Request $request): RedirectResponse
    {
        return $this->act($id, $request, fn (): mixed => $this->writes->markSigned(new MarkSignerSignedInput($id, $signerId)), 'document_templates.flash.signer_signed');
    }

    /**
     * @param array{name: string, email: string, side: string, order: string} $values
     */
    private function signerForm(Request $request, Document $document, ?Signer $signer, array $values): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = ['name' => trim($request->request->getString('name')), 'email' => trim($request->request->getString('email')), 'side' => $request->request->getString('side'), 'order' => trim($request->request->getString('order'))];
            // The screen names the field it refuses; the use case reports a signer's fields under its name.
            if ('' !== $values['email'] && false === filter_var($values['email'], \FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = $this->translator->trans('document_templates.error.invalid.email');
            }
            if (1 !== preg_match('/^\d{1,2}$/', $values['order']) || (int) $values['order'] < 1) {
                $errors['order'] = $this->translator->trans('document_templates.error.invalid.order');
            }
            if ([] === $errors) {
                $email = '' === $values['email'] ? null : $values['email'];
                try {
                    if ($signer instanceof Signer) {
                        $this->writes->updateSigner(new UpdateSignerInput($document->id(), $signer->id(), $values['name'], $values['side'], (int) $values['order'], $email, $signer->partyPersonId()));
                    } else {
                        $this->writes->addSigner(new AddSignerInput($document->id(), $values['name'], $values['side'], (int) $values['order'], $email));
                    }
                    $this->addFlash('success', $this->translator->trans($signer instanceof Signer ? 'document_templates.flash.signer_saved' : 'document_templates.flash.signer_added', ['name' => $values['name']]));

                    return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $document->id()]);
                } catch (DocumentsRefused $refused) {
                    $this->denyIfForbidden($refused);
                    $errors = $this->errors($refused, ['name', 'side'], 'name');
                }
            }
        }

        return $this->render('@DocumentTemplates/signer.html.twig', [
            'document' => $document,
            'signer' => $signer,
            'values' => $values,
            'errors' => $errors,
            'sides' => [SignerSide::Theirs->value => $this->translator->trans('document_templates.signer.side.theirs'), SignerSide::Ours->value => $this->translator->trans('document_templates.signer.side.ours')],
            'action' => $signer instanceof Signer
                ? $this->generateUrl('app_document_signer_edit', ['id' => $document->id(), 'signerId' => $signer->id()])
                : $this->generateUrl('app_document_signer_new', ['id' => $document->id()]),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @param list<RecordLink>                                         $more   the links after the first
     * @param array{typeId: string, templateId: string, title: string} $values
     * @param array<string, string>                                    $errors
     */
    private function newForm(?RecordLink $link, array $more, array $values, array $errors, int $status): Response
    {
        return $this->render('@DocumentTemplates/new.html.twig', [
            'values' => $values,
            'errors' => $errors,
            'link' => $link,
            'more' => $more,
            'linkViews' => array_map($this->targets->describe(...), array_values(array_filter([$link, ...$more]))),
            'types' => $this->screen->typeOptions(),
            'templates' => $this->screen->templateOptions(),
        ], new Response(status: $status));
    }

    /**
     * @param \Closure(): mixed $write
     */
    private function act(string $id, Request $request, \Closure $write, string $flash): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request);
        $this->document($id);
        try {
            $write();
            $this->addFlash('success', $this->translator->trans($flash));
        } catch (DocumentsRefused $refused) {
            $this->refused($refused);
        }

        return $this->redirectToRoute(self::SHOW_ROUTE, ['id' => $id]);
    }

    private function refused(DocumentsRefused $refused): void
    {
        $this->denyIfForbidden($refused);
        if (RefusalKind::NotFound === $refused->kind()) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
        $this->addFlash('error', $this->screen->refusal($refused));
    }

    /**
     * The link of a new document, from the address it was opened at.
     */
    /**
     * The link of the record the screen was opened from (link_kind and
     * link_id) and the further links (links[]=kind:id), each dropped when it
     * is malformed or repeats an earlier one, in the order given.
     *
     * @param InputBag<string>|InputBag<bool|float|int|string> $source
     *
     * @return array{?RecordLink, list<RecordLink>} the first link and the further ones
     */
    private function links(InputBag $source): array
    {
        $first = $this->link($source->getString('link_kind'), $source->getString('link_id'));
        $seen = $first instanceof RecordLink ? [$first->kind.':'.$first->id => true] : [];
        $more = [];
        $entries = $source->all()['links'] ?? [];
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            $parts = \is_string($entry) ? explode(':', $entry, 2) : [];
            $link = 2 === \count($parts) ? $this->link($parts[0], $parts[1]) : null;
            if (!$link instanceof RecordLink || isset($seen[$link->kind.':'.$link->id])) {
                continue;
            }
            $seen[$link->kind.':'.$link->id] = true;
            $more[] = $link;
        }

        return [$first, $more];
    }

    private function link(string $kind, string $id): ?RecordLink
    {
        $kind = trim($kind);
        if ('' === $kind || \strlen($kind) > DocumentLink::MAX_KIND || 1 !== preg_match('/^[a-z][a-z0-9_]*$/', $kind) || !Id::isValid($id)) {
            return null;
        }

        return new RecordLink($kind, $id);
    }

    /**
     * @param list<string> $fields the fields of the form
     *
     * @return array<string, string> the message of the refused field, by form field
     */
    private function errors(DocumentsRefused $refused, array $fields, string $fallback): array
    {
        $field = $refused->field();

        return [\in_array($field, $fields, true) ? $field : $fallback => $this->screen->refusal($refused)];
    }

    private function document(string $id): Document
    {
        return $this->store->document($id) ?? throw new NotFoundHttpException('No such document.');
    }

    private function denyUnlessStaff(): void
    {
        try {
            $this->access->denyUnlessStaff();
        } catch (DocumentsRefused) {
            throw new AccessDeniedHttpException();
        }
    }

    private function denyIfForbidden(DocumentsRefused $refused): void
    {
        if (RefusalKind::Forbidden === $refused->kind()) {
            throw new AccessDeniedHttpException();
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}

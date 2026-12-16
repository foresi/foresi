<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Integration\Ui\Controller;

use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\Api\MergeTagsInput;
use Foresi\Tags\Application\Api\RestoreTagInput;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\Api\UpdateTagInput;
use Foresi\Tags\Application\PurgeTrashedTags;
use Foresi\Tags\Application\TagReads;
use Foresi\Tags\Application\TagsAccess;
use Foresi\Tags\Application\TagsRefused;
use Foresi\Tags\Application\TagSummary;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Application\View\TagLists;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Integration\Ui\Column\TagColumns;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\Opens;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Tags, for the staff: the one list of tags of the firm with how
 * each looks and how many records carry it. New, Edit (name and colour) and
 * Merge open in a dialog over the list (the same URLs are pages of their own);
 * Trash asks nothing, its message undoes it, as for labels and tasks. The list
 * has the views All and Trash, where a tag is restored onto its records.
 */
final class TagController extends AbstractController
{
    public const string ROUTE = 'tags_settings';
    public const string TOKEN = 'tags_tag';
    public const string UNDO_FLASH = 'tags_undo';

    public function __construct(
        private readonly TagReads $reads,
        private readonly TagWrites $writes,
        private readonly TagsAccess $access,
        private readonly TranslatorInterface $translator,
        private readonly TagLists $lists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
    ) {
    }

    #[Route('/settings/tags', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessStaff();
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        // The builder's rows become the list's working filter, in its address.
        $built = $this->listTable->built($slot, $list);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $trash = static fn (ViewFilter $shown): bool => [] !== $shown->on(TagLists::TRASHED);
        $page = $this->listTable->of($slot, $list, TagColumns::LIST, self::ROUTE, 'tags', $this->reads->everything(), $this->row(...), $this->valueOf(...), static fn (TagSummary $tag): string => $tag->name, $this->translator->trans('tags.search'), TagLists::TRASHED, static fn (ViewFilter $shown): array => ['trash' => $trash($shown)]);

        return $this->render('@Tags/index.html.twig', [
            'tags' => $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot)),
            'trash' => $trash($page->shown),
            'days' => PurgeTrashedTags::DAYS,
        ]);
    }

    #[Route('/settings/tags/new', name: 'tags_tag_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessStaff();

        return $this->form($request, null, ['name' => '', 'colour' => '']);
    }

    #[Route('/settings/tags/{id}/edit', name: 'tags_tag_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $tag = $this->liveTag($id);

        return $this->form($request, $tag, ['name' => $tag->name, 'colour' => $tag->colour->value]);
    }

    /**
     * Merges this tag into another the person picks, after a confirmation that
     * says how many records change and that it cannot be undone (spec 36.18, D4).
     */
    #[Route('/settings/tags/{id}/merge', name: 'tags_tag_merge', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function merge(string $id, Request $request): Response
    {
        $tag = $this->liveTag($id);
        $targets = [];
        foreach ($this->reads->list() as $other) {
            if ($other->id !== $tag->id) {
                $targets[$other->id] = $other->name;
            }
        }
        $values = ['target' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values['target'] = $request->request->getString('target');
            if (!isset($targets[$values['target']])) {
                $errors['target'] = $this->translator->trans('tags.merge.error.target');
            } else {
                try {
                    $merged = $this->writes->merge(new MergeTagsInput($values['target'], [$tag->id]));
                    $this->addFlash('success', $this->translator->trans('tags.merge.done', ['name' => $tag->name, 'target' => $merged->tag->name(), 'records' => $merged->records]));

                    return $this->redirectToRoute(self::ROUTE, status: Response::HTTP_SEE_OTHER);
                } catch (TagsRefused $refused) {
                    $this->notFoundIfUnknown($refused);
                    $errors['form'] = $this->translator->trans('tags.refused.'.$refused->reason());
                }
            }
        }

        return $this->render('@Tags/merge.html.twig', [
            'tag' => $tag,
            'targets' => $targets,
            'values' => $values,
            'errors' => $errors,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Puts the tag in the trash, with no question first: the message says so and undoes it.
     */
    #[Route('/settings/tags/{id}/trash', name: 'tags_tag_trash', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function trash(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request);
        try {
            $tag = $this->writes->trash(new TrashTagInput($id));
            $this->addFlash(self::UNDO_FLASH, [
                'message' => $this->translator->trans('tags.trash.done', ['name' => $tag->name()]),
                'label' => $this->translator->trans('tags.trash.undo'),
                'href' => $this->generateUrl('tags_tag_restore', ['id' => $id]),
                'token' => self::TOKEN,
            ]);
        } catch (TagsRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('tags.refused.'.$refused->reason()));
        }

        return $this->redirectToRoute(self::ROUTE, status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Takes the tag out of the trash and goes back to where it was asked: the
     * trash, or the list whose message undid a trash.
     */
    #[Route('/settings/tags/{id}/restore', name: 'tags_tag_restore', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function restore(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessStaff();
        $this->checkToken($request);
        try {
            $tag = $this->writes->restore(new RestoreTagInput($id));
            $this->addFlash('success', $this->translator->trans('tags.trash.restored', ['name' => $tag->name()]));
        } catch (TagsRefused $refused) {
            $this->notFoundIfUnknown($refused);
            $this->addFlash('error', $this->translator->trans('tags.refused.'.$refused->reason()));
        }

        return $this->redirectToRoute(self::ROUTE, 'trash' === $request->request->getString('from') ? ['view' => TagLists::TRASH] : [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array{name: string, colour: string} $values
     */
    private function form(Request $request, ?TagSummary $tag, array $values): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values = ['name' => trim($request->request->getString('name')), 'colour' => $request->request->getString('colour')];
            if ('' === $values['name']) {
                $errors['name'] = $this->translator->trans('tags.error.name_required');
            }
            $colour = TagColour::tryFrom($values['colour']);
            if (!$colour instanceof TagColour && ($tag instanceof TagSummary || '' !== $values['colour'])) {
                $errors['colour'] = $this->translator->trans('tags.error.colour');
            }
            if ([] === $errors) {
                try {
                    $tag instanceof TagSummary
                        ? $this->writes->update(new UpdateTagInput($tag->id, $values['name'], $colour instanceof TagColour ? $colour->value : new Omitted()))
                        : $this->writes->create(new CreateTagInput($values['name'], $colour?->value));
                    $this->addFlash('success', $this->translator->trans('tags.saved', ['name' => $values['name']]));

                    return $this->redirectToRoute(self::ROUTE, status: Response::HTTP_SEE_OTHER);
                } catch (TagsRefused $refused) {
                    $this->notFoundIfUnknown($refused);
                    $errors['name' === $refused->field() ? 'name' : 'form'] = $this->translator->trans('tags.refused.'.$refused->reason());
                }
            }
        }
        $colours = $tag instanceof TagSummary ? [] : ['' => $this->translator->trans('tags.colour.next')];
        foreach (TagColour::cases() as $colour) {
            $colours[$colour->value] = $this->translator->trans('tags.colour.'.$colour->value);
        }

        return $this->render('@Tags/form.html.twig', [
            'tag' => $tag,
            'action' => $tag instanceof TagSummary ? $this->generateUrl('tags_tag_edit', ['id' => $tag->id]) : $this->generateUrl('tags_tag_new'),
            'values' => $values,
            'errors' => $errors,
            'colours' => $colours,
            'max' => Tag::MAX_NAME,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return array<string, mixed> a row of Ui:DataTable
     */
    private function row(TagSummary $tag, WorkingState $working): array
    {
        $row = ['id' => $tag->id, 'label' => $tag->name, 'cells' => $working->display->cells($tag)];
        if ($tag->isTrashed()) {
            return $row + ['actions' => [[
                'label' => $this->translator->trans('tags.trash.restore'),
                'href' => $this->generateUrl('tags_tag_restore', ['id' => $tag->id]),
                'method' => 'POST',
                'icon' => 'archive-restore',
                'fields' => ['from' => 'trash'],
            ]]];
        }
        $edit = $this->generateUrl('tags_tag_edit', ['id' => $tag->id]);

        return $row + [
            'href' => $edit,
            // A tag is a small record: it opens in a dialog over the list (docs/design/overlays.md).
            'opens' => Opens::DIALOG,
            'actions' => [
                ['label' => $this->translator->trans('tags.edit'), 'href' => $edit, 'icon' => 'pencil', 'dialog' => true],
                ['label' => $this->translator->trans('tags.merge.action'), 'href' => $this->generateUrl('tags_tag_merge', ['id' => $tag->id]), 'dialog' => true],
                ['label' => $this->translator->trans('tags.trash.action'), 'href' => $this->generateUrl('tags_tag_trash', ['id' => $tag->id]), 'method' => 'POST'],
            ],
        ];
    }

    /**
     * The value of a field of the list on a tag, as RowConditions compares it.
     */
    private function valueOf(TagSummary $tag, string $field): mixed
    {
        return match ($field) {
            TagLists::NAME => $tag->name,
            TagLists::RECORDS => $tag->total(),
            TagLists::TRASHED => $tag->isTrashed(),
            default => null,
        };
    }

    private function liveTag(string $id): TagSummary
    {
        $this->denyUnlessStaff();
        try {
            $tag = $this->reads->one($id);
        } catch (TagsRefused $refused) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
        if ($tag->isTrashed()) {
            throw new NotFoundHttpException('The tag is in the trash.');
        }

        return $tag;
    }

    private function notFoundIfUnknown(TagsRefused $refused): void
    {
        if ('not_found' === $refused->reason()) {
            throw new NotFoundHttpException($refused->getMessage(), $refused);
        }
    }

    private function denyUnlessStaff(): void
    {
        if (!$this->access->isStaff()) {
            throw new AccessDeniedHttpException('Only the owners and members of the firm manage its tags.');
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}

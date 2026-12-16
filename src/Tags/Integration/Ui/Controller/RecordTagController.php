<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Integration\Ui\Controller;

use Foresi\Identity\Application\OpenToGuest;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Application\TagsAccess;
use Foresi\Tags\Application\TagsRefused;
use Foresi\Tags\Application\TagTargets;
use Foresi\Tags\Contract\TagChange;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagTarget;
use Foresi\Tags\Contract\TagView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
 * The tags of one record of another module (spec 36.18, since module API 3.22): every
 * tag of the firm to tick, saved together, and for the staff a new one by its name. The
 * record's page shows them with a picker (@Tags/record_tags.html.twig) that posts here;
 * the same URL is a dialog over the page, and a page of its own without JavaScript. The
 * record's module says who may change them (TagTarget::canTag); a record the person may
 * not tag is not found, so a guest ticks the tags of a record where its module lets them,
 * though only the staff create one. After a save the person goes back to the page they came from.
 *
 * The filter sheets of the records' lists pick the tags of a "tags" field here too.
 */
final class RecordTagController extends AbstractController
{
    /** The most tags a filter's picker offers at once. */
    private const int MAX_PICK = 20;
    private const int MAX_SEARCH = 100;

    public function __construct(
        private readonly Tags $tags,
        private readonly TagTargets $targets,
        private readonly TagsAccess $access,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[OpenToGuest]
    #[Route('/tags/{kind}/{id}', name: Tags::RECORD_ROUTE, requirements: ['kind' => '[a-z][a-z0-9_]*', 'id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function record(string $kind, string $id, Request $request): Response
    {
        $target = $this->target($kind, $id);
        $current = array_map(static fn (TagView $tag): string => $tag->id, $this->tags->of($kind, [$id])[$id] ?? []);
        $return = $this->returnPath($request->isMethod('POST') ? $request->request->getString('return') : $request->query->getString('return'));
        if ($request->isMethod('POST')) {
            return $this->save($kind, $id, $current, $request, $return ?? $target->url($kind, $id) ?? '/');
        }

        return $this->render('@Tags/record.html.twig', [
            'kind' => $kind,
            'id' => $id,
            'label' => $target->label($kind, $id) ?? '',
            'tags' => $this->tags->all(),
            'checked' => $current,
            'canCreate' => $this->access->isStaff(),
            'back' => $return ?? $target->url($kind, $id),
        ]);
    }

    /**
     * The tags a filter of a list picks from, by name, those holding "q" whatever its case.
     */
    #[Route('/tags/pick', name: Tags::PICK_ROUTE, methods: ['GET'])]
    public function pick(Request $request): JsonResponse
    {
        if (!$this->access->isStaff()) {
            throw new AccessDeniedHttpException('Only the owners and members of the firm filter by tags.');
        }
        $text = mb_strtolower(trim(mb_substr($request->query->getString('q'), 0, self::MAX_SEARCH)));
        $results = [];
        foreach ($this->tags->all() as $tag) {
            if ('' === $text || str_contains(mb_strtolower($tag->name), $text)) {
                $results[] = ['id' => $tag->id, 'label' => $tag->name, 'hint' => ''];
            }
        }

        return $this->json(['results' => \array_slice($results, 0, self::MAX_PICK)]);
    }

    /**
     * @param list<string> $current
     */
    private function save(string $kind, string $id, array $current, Request $request, string $return): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(Tags::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $ticked = array_values(array_filter($request->request->all('tags'), \is_string(...)));
        $create = trim($request->request->getString('create'));
        try {
            // An id names its tag, any other value a name: the ticked and the new one in one change.
            $this->tags->set($kind, $id, $this->tags->changed($current, new TagChange(names: '' === $create ? $ticked : [...$ticked, $create])));
        } catch (TagsRefused $refused) {
            $this->addFlash('error', $this->translator->trans('tags.refused.'.$refused->reason()));
        }

        return $this->redirect($return, Response::HTTP_SEE_OTHER);
    }

    private function target(string $kind, string $id): TagTarget
    {
        $target = $this->targets->target($kind);
        if (!$target instanceof TagTarget || !Id::isValid($id) || !$target->canTag($kind, $id)) {
            throw new NotFoundHttpException(\sprintf('There is no %s whose tags you may change.', $kind));
        }

        return $target;
    }

    /**
     * A path of this site to come back to, or null for anything else: never another site.
     */
    private function returnPath(string $return): ?string
    {
        $parts = parse_url($return);
        if ('' === $return || !\is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user'])
            || !str_starts_with($return, '/') || str_starts_with($return, '//') || 1 === preg_match('/[\x00-\x20\\\\]/', $return)) {
            return null;
        }

        return $return;
    }
}

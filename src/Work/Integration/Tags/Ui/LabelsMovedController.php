<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags\Ui;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Settings → Labels became Settings → Tags (spec 36.18): an old link or bookmark
 * of the labels lands on the tags, which have the same ids.
 */
final class LabelsMovedController extends AbstractController
{
    private const string TAGS_ROUTE = 'tags_settings';

    #[Route('/settings/labels', name: 'app_labels_moved', methods: ['GET'])]
    #[Route('/settings/labels/{rest}', name: 'app_labels_moved_any', requirements: ['rest' => \Symfony\Component\Routing\Requirement\Requirement::CATCH_ALL], methods: ['GET'])]
    public function moved(): RedirectResponse
    {
        return $this->redirectToRoute(self::TAGS_ROUTE, status: Response::HTTP_MOVED_PERMANENTLY);
    }
}

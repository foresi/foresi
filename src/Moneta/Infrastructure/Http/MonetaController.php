<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Http;

use Foresi\Identity\Application\OwnerCheck;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Settings › Connections › MONETA, for the owners of the organisation.
 */
final class MonetaController extends AbstractController
{
    public const string ROUTE = 'moneta_connections';

    public function __construct(private readonly OwnerCheck $owners)
    {
    }

    #[Route('/settings/moneta', name: self::ROUTE, methods: ['GET'])]
    public function index(): Response
    {
        if (!$this->owners->isOwner()) {
            throw new AccessDeniedHttpException();
        }

        return $this->render('@Moneta/connections.html.twig');
    }
}

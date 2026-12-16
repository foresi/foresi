<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Application;

use Foresi\Invoicing\Infrastructure\Mail\RouterDocumentLinks;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes a mail's link is made from. The page it opens is a screen (Ui), but
 * the link itself, its token, its base and the checks of the base are Invoicing's,
 * so a test of them gets the route where the screens are not installed, at the
 * address the screens give it.
 */
final class DocumentLinkRoutes
{
    public static function generator(UrlGeneratorInterface $router): UrlGeneratorInterface
    {
        try {
            $router->generate(RouterDocumentLinks::ROUTE, ['token' => str_repeat('a', 43)]);

            return $router;
        } catch (RouteNotFoundException) {
            $routes = new RouteCollection();
            $routes->add(RouterDocumentLinks::ROUTE, new Route('/d/{token}'));

            return new UrlGenerator($routes, new RequestContext());
        }
    }
}

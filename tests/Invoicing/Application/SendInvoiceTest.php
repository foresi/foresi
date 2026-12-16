<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Application;

use Foresi\Invoicing\Infrastructure\Mail\RouterDocumentLinks;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class SendInvoiceTest extends SendingTestCase
{
    public function testMailLinksUseTheConfiguredBase(): void
    {
        $routes = new RouteCollection();
        $routes->add(RouterDocumentLinks::ROUTE, new Route('/d/{token}'));
        $links = new RouterDocumentLinks(new UrlGenerator($routes, new RequestContext()), 'https://invoices.example.com/app', false);

        self::assertSame('https://invoices.example.com/app/d/'.str_repeat('a', 43), $links->url(str_repeat('a', 43)));
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Infrastructure\Mail;

use Foresi\Invoicing\Infrastructure\Mail\RouterDocumentLinks;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouterDocumentLinksTest extends TestCase
{
    public function testAnInstallationWithThePageServesTheLink(): void
    {
        $routes = new RouteCollection();
        $routes->add(RouterDocumentLinks::ROUTE, new Route('/d/{token}'));

        self::assertTrue($this->links($routes)->served());
    }

    public function testAnInstallationWithoutItsScreensHasNoPageToLinkTo(): void
    {
        self::assertFalse($this->links(new RouteCollection())->served());
    }

    private function links(RouteCollection $routes): RouterDocumentLinks
    {
        return new RouterDocumentLinks(new UrlGenerator($routes, new RequestContext()), 'https://invoices.example.com', false);
    }
}

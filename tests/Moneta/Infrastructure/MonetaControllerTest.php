<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Role;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Moneta\Infrastructure\Http\MonetaController;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The MONETA page is routed under Settings, for the owners; what it shows is another task's.
 * The shell tells the owners about their connections on the other pages.
 */
final class MonetaControllerTest extends WebTestCase
{
    public function testTheRouteIsUnderSettings(): void
    {
        self::bootKernel();

        $route = self::getContainer()->get(RouterInterface::class)->getRouteCollection()->get(MonetaController::ROUTE);

        self::assertNotNull($route);
        self::assertSame('/settings/moneta', $route->getPath());
        self::assertSame(['GET'], $route->getMethods());
    }

    public function testAnOwnerOpensThePage(): void
    {
        $client = $this->signedIn(Role::Owner);

        $client->request('GET', '/settings/moneta');

        self::assertResponseIsSuccessful();
    }

    public function testAMemberIsRefused(): void
    {
        $client = $this->signedIn(Role::Member);

        $client->request('GET', '/settings/moneta');

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheShellShowsAnOwnerTheExpiryOnAnotherPage(): void
    {
        $client = $this->signedIn(Role::Owner);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(MonetaConnections::class)->add(new MonetaConnection('Main', 'sealed-token', new \DateTimeImmutable('+5 days'), 'user-1', new \DateTimeImmutable('-1 day')));
        $em->flush();

        $client->request('GET', '/settings/profile');

        self::assertSelectorTextContains('body', 'The MONETA token "Main" expires in');
        self::assertStringContainsString('href="/settings/moneta"', (string) $client->getResponse()->getContent());
    }

    private function signedIn(Role $role): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $browser = new SignedInBrowser($client, self::getContainer()->get(EntityManagerInterface::class));
        $browser->seed('en', $role);
        $browser->signIn();

        return $client;
    }
}

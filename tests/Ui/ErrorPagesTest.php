<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui;

use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Ui\Support\ErrorProbeController;
use Foresi\Ui\Error\ErrorPages;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The error pages as production shows them: the kernel runs without debug.
 */
final class ErrorPagesTest extends WebTestCase
{
    private KernelBrowser $client;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        $this->client = self::createClient(['debug' => false]);
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    /**
     * Nobody is signed in, so the page speaks the instance's default language, Czech.
     */
    public function testAnAddressNoRouteMatchesIsPageNotFoundInThePlainFrame(): void
    {
        $this->client->request('GET', '/no-such-page');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextSame('h1', 'Stránka nenalezena');
        self::assertSelectorExists('[data-error-page="not_found"]');
        self::assertSelectorNotExists('#rail');
        self::assertSelectorNotExists('[data-error-reference]');
        self::assertSelectorTextContains('main a[href="/"]', 'Přejít do Foresi');
        self::assertPageTitleSame('Stránka nenalezena · Foresi');
        $this->assertTellsNothingOfTheFailure();
    }

    public function testNotFoundOfASignedInPersonIsInsideTheAppShell(): void
    {
        $this->signIn();

        $this->client->request('GET', '/_test/error/404');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorExists('#rail');
        self::assertSelectorTextSame('main h1', 'Page not found');
        self::assertSelectorExists('main [data-error-page="not_found"]');
        self::assertSelectorTextContains('main a[href="/"]', 'Go to the dashboard');
        $this->assertTellsNothingOfTheFailure();
    }

    public function testNoAccessOfASignedInPersonIsInsideTheAppShell(): void
    {
        $this->signIn();

        $this->client->request('GET', '/_test/error/403');

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorExists('#rail');
        self::assertSelectorTextSame('main h1', 'You do not have access to this page');
        self::assertSelectorExists('main [data-error-page="forbidden"]');
        $this->assertTellsNothingOfTheFailure();
    }

    public function testAServerErrorIsAPlainPageWithTheReferenceOfTheRequest(): void
    {
        $this->signIn();

        $this->client->request('GET', '/_test/error/500');

        self::assertResponseStatusCodeSame(500);
        self::assertSelectorNotExists('#rail');
        self::assertSelectorTextSame('h1', 'Sorry, there is a problem with the service');
        self::assertSelectorExists('[data-error-page="server"]');
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $this->client->getCrawler()->filter('[data-error-reference]')->text());
        $this->assertTellsNothingOfTheFailure();
    }

    public function testTheReferenceIsTheOneTheLogCarries(): void
    {
        $this->signIn();
        $log = self::getContainer()->getParameter('kernel.cache_dir').'/test.log';
        self::assertIsString($log);
        $before = is_file($log) ? (int) filesize($log) : 0;

        $this->client->request('GET', '/_test/error/500');

        $reference = $this->client->getCrawler()->filter('[data-error-reference]')->text();
        $written = (string) file_get_contents($log, offset: $before);
        self::assertStringContainsString(ErrorProbeController::SECRET, $written);
        self::assertStringContainsString($reference, $written);
    }

    public function testTheServerErrorPageRendersWhenTheDatabaseIsGone(): void
    {
        $this->signIn();
        $em = $this->browser->em();
        new SchemaTool($em)->dropSchema($em->getMetadataFactory()->getAllMetadata());
        $em->clear();

        // Loading the signed-in person fails: the request ends before any page could read the
        // database, and the page speaks the instance's default language, Czech.
        $this->client->request('GET', '/');

        self::assertResponseStatusCodeSame(500);
        self::assertSelectorTextSame('h1', 'Omlouváme se, nastal problém');
        self::assertSelectorExists('[data-error-reference]');
        self::assertStringNotContainsString('SQLSTATE', (string) $this->client->getResponse()->getContent());
    }

    public function testAnyOtherStatusGetsTheGenericPageWithItsCode(): void
    {
        $this->signIn();

        $this->client->request('GET', '/_test/error/405');

        self::assertResponseStatusCodeSame(405);
        self::assertSelectorTextSame('h1', 'Sorry, the request could not be completed');
        self::assertSelectorTextContains('[data-error-page="generic"]', 'Error code: 405');
        $this->assertTellsNothingOfTheFailure();
    }

    public function testMaintenanceIsTheServiceUnavailablePage(): void
    {
        $this->signIn();

        $this->client->request('GET', '/_test/error/503');

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextSame('h1', 'Sorry, the service is unavailable');
        self::assertSelectorExists('[data-error-reference]');
    }

    public function testThePageIsInTheSignedInPersonsLanguage(): void
    {
        $this->browser->seed('cs');
        $this->browser->signIn();

        $this->client->request('GET', '/_test/error/403');

        self::assertSelectorTextSame('main h1', 'K této stránce nemáte přístup');
    }

    public function testTheApiKeepsItsJsonProblem(): void
    {
        $this->client->request('GET', '/api/v1/no-such-endpoint', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());
    }

    public function testARequestForJsonGetsNoHtmlPage(): void
    {
        $this->signIn();

        $this->client->request('GET', '/_test/error/500', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(500);
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());
        $this->assertTellsNothingOfTheFailure();
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function statuses(): iterable
    {
        yield 'bad request' => [400, 'generic'];
        yield 'no access' => [403, 'forbidden'];
        yield 'not found' => [404, 'not_found'];
        yield 'gone' => [410, 'not_found'];
        yield 'too many' => [429, 'too_many'];
        yield 'server' => [500, 'server'];
        yield 'bad gateway' => [502, 'server'];
        yield 'maintenance' => [503, 'unavailable'];
    }

    #[DataProvider('statuses')]
    public function testEachStatusHasItsKind(int $status, string $kind): void
    {
        self::assertSame($kind, ErrorPages::kind($status));
    }

    private function signIn(): void
    {
        $this->browser->seed();
        $this->browser->signIn();
    }

    private function assertTellsNothingOfTheFailure(): void
    {
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(ErrorProbeController::SECRET, $content);
        self::assertStringNotContainsString('Symfony', $content);
        self::assertStringNotContainsString('Stack Trace', $content);
    }
}

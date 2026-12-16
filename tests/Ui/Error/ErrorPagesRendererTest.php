<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\Error;

use Foresi\Shared\Application\Http\RequestReference;
use Foresi\Ui\Error\ErrorPages;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\ErrorRenderer\ErrorRendererInterface;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * When the error pages step aside for the framework's renderer, and the address they send a
 * person back to: the paths the functional tests in prod mode cannot reach.
 */
final class ErrorPagesRendererTest extends TestCase
{
    public function testWithoutARequestTheFrameworkRenders(): void
    {
        self::assertSame('framework', $this->render(new RequestStack(), debug: false));
    }

    public function testDebugModeKeepsTheFrameworkPage(): void
    {
        self::assertSame('framework', $this->render($this->stack(Request::create('/missing')), debug: true));
    }

    public function testThePreviewOfAnErrorPageInDebugModeShowsTheOwnPage(): void
    {
        $request = Request::create('/missing');
        $request->attributes->set('showException', false);

        self::assertSame('not_found|/', $this->render($this->stack($request), debug: true));
    }

    public function testWithoutDebugModeTheOwnPageShowsWhateverTheAttributeSays(): void
    {
        $request = Request::create('/missing');
        $request->attributes->set('showException', false);

        self::assertSame('not_found|/', $this->render($this->stack($request), debug: false));
    }

    public function testTheRestApiKeepsTheFrameworkRenderer(): void
    {
        self::assertSame('framework', $this->render($this->stack(Request::create('/api/contacts/missing')), debug: false));
    }

    public function testMcpKeepsTheFrameworkRenderer(): void
    {
        self::assertSame('framework', $this->render($this->stack(Request::create('/mcp')), debug: false));
    }

    public function testTheWayBackKeepsTheBasePathOfTheInstance(): void
    {
        $request = Request::create('/foresi/missing', server: [
            'SCRIPT_NAME' => '/foresi/index.php',
            'SCRIPT_FILENAME' => '/srv/foresi/public/index.php',
        ]);

        self::assertSame('not_found|/foresi/', $this->render($this->stack($request), debug: false));
    }

    private function stack(Request $request): RequestStack
    {
        return new RequestStack([$request]);
    }

    private function render(RequestStack $requests, bool $debug): string
    {
        $inner = new class implements ErrorRendererInterface {
            public function render(\Throwable $exception): FlattenException
            {
                return FlattenException::createFromThrowable($exception)->setAsString('framework');
            }
        };
        $reference = new class implements RequestReference {
            public function value(): string
            {
                return '0123456789ab';
            }
        };
        $twig = new Environment(new ArrayLoader(['@Ui/error/plain.html.twig' => '{{ kind }}|{{ home_url }}']));
        $pages = new ErrorPages($inner, $twig, $requests, $reference, new NullLogger(), $debug);

        return $pages->render(new NotFoundHttpException())->getAsString();
    }
}

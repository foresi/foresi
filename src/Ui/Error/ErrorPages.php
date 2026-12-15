<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Error;

use Foresi\Shared\Application\Http\RequestReference;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\AppVariable;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\ErrorHandler\ErrorRenderer\ErrorRendererInterface;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * The error pages of the screens: what a person sees instead of the framework's page when a
 * request fails in production. Each says in plain words what happened and what to do next, and
 * never what failed inside (GOV.UK Design System, "Page not found pages" and "There is a
 * problem with the service pages"); a server error adds the reference of the request, which
 * the log carries too (RequestReference), for the person to send to whoever runs Foresi.
 *
 * A signed-in person gets "not found" and "no access" inside the app shell, where they can go
 * on from the navigation. Every other page, and every page of a person not signed in, uses the
 * plain frame of the sign-in pages, which needs no database and no module: a page that fails
 * to render falls back to it, and that to the framework's own page.
 *
 * Debug mode keeps the framework's page with the exception, and a request for anything but
 * HTML, or of the REST API or MCP, keeps the renderer it had: they answer with JSON.
 */
#[AsDecorator('error_renderer.html')]
final readonly class ErrorPages implements ErrorRendererInterface
{
    private const array SHELL_STATUSES = [Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND];
    private const array MACHINE_PATHS = ['/api/', '/mcp'];

    public function __construct(
        #[AutowireDecorated] private ErrorRendererInterface $inner,
        private Environment $twig,
        private RequestStack $requests,
        private RequestReference $reference,
        private LoggerInterface $logger,
        #[Autowire(param: 'kernel.debug')] private bool $debug,
    ) {
    }

    public function render(\Throwable $exception): FlattenException
    {
        $request = $this->requests->getCurrentRequest();
        if (!$request instanceof Request || !$this->showsPage($request)) {
            return $this->inner->render($exception);
        }

        $error = FlattenException::createFromThrowable($exception);
        $status = $error->getStatusCode();
        $context = [
            'status_code' => $status,
            'kind' => self::kind($status),
            'reference' => $status >= Response::HTTP_INTERNAL_SERVER_ERROR ? $this->reference->value() : null,
            // The start: the dashboard of a signed-in person, the sign-in page of anyone else.
            'home_url' => $request->getBasePath().'/',
            'signed_in' => $this->signedIn(),
        ];

        if ($context['signed_in'] && \in_array($status, self::SHELL_STATUSES, true)) {
            $page = $this->tryRender('@Ui/error/shell.html.twig', $context);
            if (null !== $page) {
                return $error->setAsString($page);
            }
        }
        $page = $this->tryRender('@Ui/error/plain.html.twig', $context);

        return null === $page ? $this->inner->render($exception) : $error->setAsString($page);
    }

    /**
     * What the page says: not_found, forbidden, too_many, unavailable, server or, for any
     * other status such as 400 or 405, generic.
     */
    public static function kind(int $status): string
    {
        return match (true) {
            Response::HTTP_NOT_FOUND === $status, Response::HTTP_GONE === $status => 'not_found',
            Response::HTTP_FORBIDDEN === $status => 'forbidden',
            Response::HTTP_TOO_MANY_REQUESTS === $status => 'too_many',
            Response::HTTP_SERVICE_UNAVAILABLE === $status => 'unavailable',
            $status >= Response::HTTP_INTERNAL_SERVER_ERROR => 'server',
            default => 'generic',
        };
    }

    /**
     * A page for a person's browser: not in debug mode (unless the preview of /_error asks for
     * it), not for the API or MCP, and only when HTML is what the request accepts.
     */
    private function showsPage(Request $request): bool
    {
        if ($this->debug && $request->attributes->getBoolean('showException', true)) {
            return false;
        }
        foreach (self::MACHINE_PATHS as $prefix) {
            if (str_starts_with($request->getPathInfo(), $prefix)) {
                return false;
            }
        }

        return 'html' === $request->getPreferredFormat('html');
    }

    /**
     * Whether the request was signed in when it failed: a failure before the firewall, such
     * as an address no route matches, has no user yet and gets the plain page.
     */
    private function signedIn(): bool
    {
        $app = $this->twig->getGlobals()['app'] ?? null;
        try {
            return $app instanceof AppVariable && \is_object($app->getUser());
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function tryRender(string $template, array $context): ?string
    {
        try {
            return $this->twig->render($template, $context);
        } catch (\Throwable $failure) {
            $this->logger->error('The error page {template} failed to render: {message}', ['template' => $template, 'message' => $failure->getMessage(), 'exception' => $failure]);

            return null;
        }
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Application;

use Foresi\Invoicing\Application\DocumentLinks;

/**
 * The links of the sending tests, set in the container once: a test that sends
 * on another base, or as an installation without the screens, switches what it
 * delegates to, as the container refuses to replace a service a second time.
 */
final class SwitchedDocumentLinks implements DocumentLinks
{
    public function __construct(private DocumentLinks $links)
    {
    }

    public function use(DocumentLinks $links): void
    {
        $this->links = $links;
    }

    public function url(string $token): string
    {
        return $this->links->url($token);
    }

    public function page(string $route, array $parameters = []): ?string
    {
        return $this->links->page($route, $parameters);
    }

    public function allowed(): bool
    {
        return $this->links->allowed();
    }

    public function served(): bool
    {
        return $this->links->served();
    }

    public function secure(): bool
    {
        return $this->links->secure();
    }
}

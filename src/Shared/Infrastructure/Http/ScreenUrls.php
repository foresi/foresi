<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Http;

use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The address of a screen, for code that runs with or without screens (plan 36.4):
 * a record's link in the API, a calendar entry or an e-mail. An instance without
 * Ui, or without the module whose screen it is, has no such route, and the
 * address is null.
 */
final readonly class ScreenUrls
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    /**
     * @param array<string, mixed>                                            $parameters
     * @param UrlGeneratorInterface::ABSOLUTE_*|UrlGeneratorInterface::*_PATH $type
     */
    public function of(string $route, array $parameters = [], int $type = UrlGeneratorInterface::ABSOLUTE_PATH): ?string
    {
        try {
            return $this->urls->generate($route, $parameters, $type);
        } catch (RouteNotFoundException) {
            return null;
        }
    }
}

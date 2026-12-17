<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Export;

use Foresi\Privacy\Application\Export\Readme;
use Twig\Environment;

/**
 * README.html of an export from the module's template, in the language asked.
 */
final readonly class TwigReadme implements Readme
{
    public function __construct(private Environment $twig)
    {
    }

    public function render(array $context, string $locale): string
    {
        return $this->twig->render('@Privacy/export/readme.html.twig', $context + ['locale' => $locale]);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

/**
 * Renders the readable part of an export, README.html, in a language.
 */
interface Readme
{
    /**
     * @param array<string, mixed> $context
     */
    public function render(array $context, string $locale): string;
}

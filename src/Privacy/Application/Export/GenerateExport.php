<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

/**
 * Generate the export of a request, its README in the language of the owner
 * who asked.
 */
final readonly class GenerateExport
{
    public function __construct(
        public string $requestId,
        public string $locale,
    ) {
    }
}

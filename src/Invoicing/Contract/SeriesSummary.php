<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * A number series of the firm as another module sees it (since module API 4.0).
 */
final readonly class SeriesSummary
{
    public function __construct(
        public string $id,
        public string $name,
        public SeriesFormat $format,
        public DocumentKind $kind,
        public bool $isDefault,
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

/**
 * A file a source added to an export: whose it is, its name, where it goes in
 * the ZIP, where it is read from, and whether it was there to read.
 */
final readonly class ExportedFile
{
    public function __construct(
        public string $module,
        public string $record,
        public string $id,
        public string $name,
        public string $entry,
        public string $source,
        public bool $readable,
    ) {
    }
}

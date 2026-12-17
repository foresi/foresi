<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

/**
 * An entry of the audit log the erasure redacted, and the fields of it whose
 * values it replaced.
 */
final readonly class RedactedEntry
{
    /**
     * @param non-empty-list<string> $fields
     */
    public function __construct(
        public string $entryId,
        public string $entityClass,
        public string $entityId,
        public array $fields,
    ) {
    }
}

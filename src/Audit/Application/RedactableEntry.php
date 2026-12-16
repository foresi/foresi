<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Application;

/**
 * An entry of the audit log as the redaction of a person's data reads it
 * (AuditRedaction): which entity and root it describes, and its changes.
 */
final readonly class RedactableEntry
{
    /**
     * @param array<string, array<mixed>> $changes field => [old, new]
     */
    public function __construct(
        public string $id,
        public string $entityClass,
        public string $entityId,
        public string $rootClass,
        public string $rootId,
        public array $changes,
    ) {
    }
}

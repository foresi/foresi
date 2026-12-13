<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Audit\Domain\AuditRootRef;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;

/**
 * The record kinds that carry tags, offered by other modules.
 */
final readonly class TagTargets
{
    /**
     * @param iterable<TagTarget> $targets
     */
    public function __construct(private iterable $targets)
    {
    }

    public function target(string $kind): ?TagTarget
    {
        foreach ($this->targets as $target) {
            if (\in_array($kind, $target->kinds(), true)) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> the label of each kind on offer, by kind, sorted by kind
     */
    public function kinds(): array
    {
        $kinds = [];
        foreach ($this->targets as $target) {
            foreach ($target->kinds() as $kind) {
                $kinds[$kind] = $target->kindLabel($kind);
            }
        }
        ksort($kinds);

        return $kinds;
    }

    /**
     * Whose history a link of the record goes to, as the audit log reads it.
     */
    public function auditRoot(string $kind, string $recordId): ?AuditRootRef
    {
        $root = $this->target($kind)?->auditRoot($kind, $recordId);

        return $root instanceof TagAuditRoot ? new AuditRootRef($root->class, $root->id) : null;
    }

    public function changed(string $kind, string $recordId): void
    {
        $this->target($kind)?->tagsChanged($kind, $recordId);
    }
}

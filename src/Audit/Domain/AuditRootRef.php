<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Domain;

/**
 * The root of an audited entity named by its class and id, for an entity that
 * belongs to a record of another module it holds no reference to, such as a tag
 * on a task: AuditRooted::auditRoot() returns it instead of the root itself.
 */
final readonly class AuditRootRef
{
    /**
     * @param class-string $class the entity class of the root, as its history is read by
     */
    public function __construct(public string $class, public string $id)
    {
    }
}

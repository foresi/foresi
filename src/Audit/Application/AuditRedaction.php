<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Application;

/**
 * The one way to change entries of the append-only audit log (ADR 0062): the
 * erasure of a person's data on their request replaces the person's values
 * in the changes of the entries of records it erased. The time, the actor,
 * the entity, the kind of change and the field names stay. Nothing else may
 * change an entry; the audit listener still refuses every update through the
 * ORM.
 */
interface AuditRedaction
{
    /**
     * The entries of the entities with these ids and of everything rooted on
     * them, after storing the work of the unit so far, so the entries the
     * work wrote are among them.
     *
     * @param list<string> $ids
     *
     * @return list<RedactableEntry> oldest first
     */
    public function entriesOf(array $ids): array;

    /**
     * Replaces the changes of an entry, in the transaction of the caller.
     *
     * @param array<string, array<mixed>> $changes field => [old, new], the same fields as before
     */
    public function redact(RedactableEntry $entry, array $changes): void;
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

/**
 * The audit entries about records, for their history in an export (ADR 0058).
 */
interface RecordHistories
{
    /**
     * The entries whose entity is one of the records, oldest first: when, the
     * action, the kind of actor and its user, and the changes.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<array{at: string, action: string, actor: array{kind: string, user_id: ?string}, changes: array<string, mixed>}>> by record id; a record without entries is left out
     */
    public function of(array $ids): array;
}

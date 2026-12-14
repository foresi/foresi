<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

use Foresi\Shared\Contract\Refused;

/**
 * The tags of records, for the module that owns the records (since module API
 * 3.18). Call it from Integration/Tags/ only, so the module works without Tags.
 * Tags in the trash show on no record.
 */
interface Tags
{
    /**
     * The tags of each record that carries some, by name, in one query.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<TagView>> by record id
     */
    public function of(string $kind, array $ids): array;

    /**
     * Gives the record exactly these tags, in the caller's unit of work when it
     * has one: each added or removed link is audited under the record, and the
     * target is told when something changed. A tag given twice counts once.
     *
     * @param list<string> $tagIds
     *
     * @throws Refused not_found when the kind has no target or the person may not change the record's tags,
     *                 tag_not_found (field tagIds, details tag_id) for an id of no tag out of the trash
     */
    public function set(string $kind, string $id, array $tagIds): void;

    /**
     * How a query over records of the kind under the alias reaches their live tags, for
     * a filter by tags in a list, the REST API or MCP (since module API 3.19).
     *
     * @throws \InvalidArgumentException for a kind or an alias that is not snake case, as they go into the DQL
     */
    public function filter(string $kind, string $alias): TagFilter;
}

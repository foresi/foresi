<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

use Foresi\Shared\Contract\Refused;
use Foresi\Ui\Contract\Relation;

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
     * The filter of a list by its rows' tags (Ui's to-many relation, key "tags"):
     * whether a row has any tag, and whether one of them is so named.
     *
     * @param string $alias the list query's alias of the record, whose "id" the links point to
     */
    public function relation(string $kind, string $alias): Relation;
}

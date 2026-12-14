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

    /**
     * The tags of the firm out of the trash, by name, as a picker offers them (since module API 3.20).
     *
     * @return list<TagView>
     */
    public function all(): array;

    /**
     * The ids of the tags a record carries after a change written over the API
     * (spec 36.18 D6, since module API 3.20), from the ids it carries now; set()
     * then gives them to the record. A value that is the id of a tag names it, any
     * other a name, matched whatever its case. A name of no tag is created, gray
     * when no colour is free, when the person may create tags (the staff, D2);
     * removing what the record does not carry changes nothing. It also serves what
     * gives records their tags without being tagged itself, such as a recurring task.
     *
     * @param list<string> $current the ids the record carries now
     *
     * @return list<string> each once, the kept first, then the added in the order given
     *
     * @throws Refused tags_conflict (field tags) when a replacing key comes with another key;
     *                 tag_not_found (field tagIds, tags or addTags, details tag_id or name) for an id
     *                 of no tag out of the trash, or a name of none that the person may not create;
     *                 name_required or name_too_long (field tags or addTags) for a name that cannot be one
     */
    public function changed(array $current, TagChange $change): array;

    /**
     * Lets go of every tag of a record that is deleted for good, those in the
     * trash too, without telling its module; each link removed is audited alone
     * (since module API 3.20).
     */
    public function forget(string $kind, string $id): void;
}

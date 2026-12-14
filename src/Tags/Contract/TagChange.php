<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

/**
 * A change of a record's tags as a REST or MCP write gives it (spec 36.18 D6,
 * since module API 3.20): the tags it carries replaced by ids ("tag_ids") or by
 * names ("tags"), or some added ("add_tags") and some removed ("remove_tags"),
 * each a name or an id. Tags::changed() checks the keys go together and gives
 * the ids the record carries after it.
 */
final readonly class TagChange
{
    /**
     * @param list<string>|null $ids    the ids that replace the record's tags, null to keep them
     * @param list<string>|null $names  the names that replace the record's tags, null to keep them
     * @param list<string>      $add    names or ids to add
     * @param list<string>      $remove names or ids to take away
     */
    public function __construct(
        public ?array $ids = null,
        public ?array $names = null,
        public array $add = [],
        public array $remove = [],
    ) {
    }

    /**
     * Whether it changes nothing: no key was given.
     */
    public function isEmpty(): bool
    {
        return null === $this->ids && null === $this->names && [] === $this->add && [] === $this->remove;
    }
}

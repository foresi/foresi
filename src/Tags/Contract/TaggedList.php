<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

/**
 * A list whose rows are tagged records of one kind (TaggedLists).
 *
 * Since module API 4.0.
 */
final readonly class TaggedList
{
    /**
     * @param string $kind  the record kind, snake case, as the TagTarget answers for it
     * @param string $alias the list query's alias of the record, snake case, whose "id" the links point to
     */
    public function __construct(public string $kind, public string $alias)
    {
    }
}

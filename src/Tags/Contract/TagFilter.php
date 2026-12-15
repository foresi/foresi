<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

/**
 * How a query over records of one kind reaches their live tags (Tags::filter): the DQL
 * to add after an EXISTS (SELECT 1 FROM ...), and the expressions of the tag in it.
 * Tags in the trash count for no record.
 *
 * Since module API 4.0.
 */
final readonly class TagFilter
{
    /**
     * @param string $within the DQL from "FROM" on, without it, that joins the record's alias to its tags
     * @param string $name   the tag's name in it
     * @param string $id     the tag's id in it
     */
    public function __construct(public string $within, public string $name, public string $id)
    {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Tags\Domain\Tag;

/**
 * What a merge did: the tag that stays, how many tags went into it, and how
 * many records changed.
 */
final readonly class MergedTags
{
    public function __construct(public Tag $tag, public int $merged, public int $records)
    {
    }
}

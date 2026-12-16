<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an agent should know about the tools of Tags.
 */
final readonly class TagsMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Tags: the firm has one list of tags for every kind of record. List the tags before you create one, and use an existing tag rather than a near duplicate. Merging tags cannot be undone: ask the person first.';
    }
}

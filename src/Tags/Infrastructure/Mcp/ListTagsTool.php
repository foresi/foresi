<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;
use Foresi\Tags\Application\TagReads;
use Foresi\Tags\Application\TagsRefused;
use Foresi\Tags\Infrastructure\Api\TagsJson;

/**
 * The tags of the firm, as GET /api/v1/tags answers them.
 */
final readonly class ListTagsTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private TagReads $reads)
    {
    }

    public function name(): string
    {
        return 'foresi_list_tags';
    }

    public function title(): string
    {
        return 'List tags';
    }

    public function scope(): string
    {
        return 'tags:read';
    }

    public function description(): string
    {
        return 'Returns the one list of tags of the firm by name, {items}, each {id, name, colour, records (kind, count), record_count, trashed}; the tags in the trash instead when trashed is true. Look for a tag here before you create one with foresi_create_tag.';
    }

    public function staffOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['trashed' => ['type' => 'boolean', 'description' => 'true lists the tags in the trash instead.']],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $tags = $this->reads->list(ToolSchema::flag($arguments, 'trashed'));
        } catch (TagsRefused $refused) {
            throw ToolRefusal::of($refused);
        }
        $count = \count($tags);

        return new ToolOutput(['items' => array_map(TagsJson::tag(...), $tags)], 1 === $count ? '1 tag.' : \sprintf('%d tags.', $count));
    }
}

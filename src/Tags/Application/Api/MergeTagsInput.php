<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Tags merged into another over the API and MCP (ADR 0032, spec 36.18 D4).
 */
#[Operation(
    name: 'tags.merge',
    method: 'POST',
    path: '/api/v1/tags/{tagId}/merge',
    tool: 'foresi_merge_tags',
    scope: 'tags:write',
    title: 'Merge tags into one',
    description: 'Every record that carries one of the merged tags gets the tag of tag_id instead, once, and the merged tags are deleted for good: this cannot be undone. Each record\'s history shows the change. Ask the person before you call it, saying how many records change.',
    destructive: true,
    response: 'Tag',
    staffOnly: true,
)]
final readonly class MergeTagsInput
{
    /**
     * @param list<string> $mergedTagIds
     */
    public function __construct(
        #[Field('The id of the tag that stays.', format: 'uuid')]
        public string $tagId,
        #[Field('The ids of the tags merged into it, out of the trash; each is deleted for good.', items: 'string')]
        public array $mergedTagIds,
    ) {
    }
}

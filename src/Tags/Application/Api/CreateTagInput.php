<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;
use Foresi\Tags\Domain\Tag;

/**
 * A new tag of the firm over the API and MCP (ADR 0032).
 */
#[Operation(
    name: 'tags.create',
    method: 'POST',
    path: '/api/v1/tags',
    tool: 'foresi_create_tag',
    scope: 'tags:write',
    title: 'Create a tag',
    description: 'Adds a tag to the one list of the firm, which every kind of record shares. A name another tag has, whatever its case, is refused with that tag\'s id as existing_id: use that tag instead. Without a colour the tag gets the first colour no tag has yet, gray when all are taken. Search foresi_list_tags before you create one.',
    status: 201,
    response: 'Tag',
    staffOnly: true,
)]
final readonly class CreateTagInput
{
    public function __construct(
        #[Field('The name, such as "VIP".', maxLength: Tag::MAX_NAME)]
        public string $name,
        #[Field('The colour, a tone of the brand palette; left out, the first one no tag has.', enum: ['blue', 'green', 'purple', 'amber', 'teal', 'pink', 'red', 'gray'])]
        public ?string $colour = null,
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;
use Foresi\Tags\Domain\Tag;

/**
 * A tag renamed or recoloured over the API and MCP (ADR 0032): the fields given
 * change, the rest stay.
 */
#[Operation(
    name: 'tags.update',
    method: 'PATCH',
    path: '/api/v1/tags/{tagId}',
    tool: 'foresi_update_tag',
    scope: 'tags:write',
    title: 'Rename or recolour a tag',
    description: 'Changes the name or the colour of a tag on every record that carries it. A name another tag has, whatever its case, is refused with that tag\'s id as existing_id: merge the two with foresi_merge_tags instead. A tag in the trash is refused until it is restored with foresi_restore_tag.',
    response: 'Tag',
    staffOnly: true,
)]
final readonly class UpdateTagInput
{
    public function __construct(
        #[Field('The id of the tag.', format: 'uuid')]
        public string $tagId,
        #[Field('The new name.', maxLength: Tag::MAX_NAME)]
        public string|Omitted $name = new Omitted(),
        #[Field('The new colour, a tone of the brand palette.', enum: ['blue', 'green', 'purple', 'amber', 'teal', 'pink', 'red', 'gray'])]
        public string|Omitted $colour = new Omitted(),
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A tag put in the trash over the API and MCP (ADR 0032).
 */
#[Operation(
    name: 'tags.trash',
    method: 'POST',
    path: '/api/v1/tags/{tagId}/trash',
    tool: 'foresi_trash_tag',
    scope: 'tags:write',
    title: 'Put a tag in the trash',
    description: 'Puts a tag in the trash: it shows on no record and its name is free, and it is removed for good after 30 days unless restored with foresi_restore_tag, which brings it back on the same records. Trashing a tag in the trash changes nothing. Ask the person before you call it.',
    destructive: true,
    response: 'Tag',
    staffOnly: true,
)]
final readonly class TrashTagInput
{
    public function __construct(
        #[Field('The id of the tag.', format: 'uuid')]
        public string $tagId,
    ) {
    }
}

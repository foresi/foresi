<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A tag taken out of the trash over the API and MCP (ADR 0032).
 */
#[Operation(
    name: 'tags.restore',
    method: 'POST',
    path: '/api/v1/tags/{tagId}/restore',
    tool: 'foresi_restore_tag',
    scope: 'tags:write',
    title: 'Restore a tag from the trash',
    description: 'Takes a tag out of the trash, back on the records it was on. Refused with existing_id while another tag has its name. Restoring a tag out of the trash changes nothing.',
    response: 'Tag',
    staffOnly: true,
)]
final readonly class RestoreTagInput
{
    public function __construct(
        #[Field('The id of the tag.', format: 'uuid')]
        public string $tagId,
    ) {
    }
}

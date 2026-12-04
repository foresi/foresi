<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

#[Operation(name: 'things.rename', method: 'PATCH', path: '/api/v1/things/{thingId}/name', tool: 'foresi_rename_thing', scope: 'things:write', title: 'Rename a thing', description: 'Renames a thing.', mcp: false)]
final readonly class RestOnlyThingInput
{
    public function __construct(
        #[Field('The id of the thing.', format: 'uuid')]
        public string $thingId,
        #[Field('Its new name.')]
        public string $name,
    ) {
    }
}

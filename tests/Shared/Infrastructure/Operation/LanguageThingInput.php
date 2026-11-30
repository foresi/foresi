<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Application\Language\LanguageCode;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;

#[Operation(name: 'things.speak', method: 'PATCH', path: '/api/v1/things/{thingId}/language', tool: 'foresi_speak_thing', scope: 'things:write', title: 'Set the language of a thing', description: 'Sets the language of a thing.', response: 'Thing')]
final readonly class LanguageThingInput
{
    public function __construct(
        #[Field('The id of the thing.', format: 'uuid')]
        public string $thingId,
        #[Field('The language it speaks.')]
        #[LanguageCode]
        public string|Omitted $language = new Omitted(),
    ) {
    }
}

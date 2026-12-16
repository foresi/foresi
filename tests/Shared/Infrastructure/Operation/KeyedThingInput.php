<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

#[Operation(name: 'things.pay', method: 'POST', path: '/api/v1/things/{thingId}/payments', tool: 'foresi_pay_thing', scope: 'things:write', title: 'Pay a thing', description: 'Pays a thing.', status: 201, requiresIdempotencyKey: true)]
final readonly class KeyedThingInput
{
    public function __construct(
        #[Field('The id of the thing.', format: 'uuid')]
        public string $thingId,
        #[Field('How much.')]
        public string $amount,
    ) {
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final class RestOnlyThingHandler implements OperationHandler
{
    public static function input(): string
    {
        return RestOnlyThingInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        return new OperationOutput(['ok' => true], 'Renamed.');
    }
}

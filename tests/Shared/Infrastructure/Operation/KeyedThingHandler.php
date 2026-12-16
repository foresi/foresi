<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final class KeyedThingHandler implements OperationHandler
{
    public int $runs = 0;

    public static function input(): string
    {
        return KeyedThingInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        ++$this->runs;

        return new OperationOutput(['paid' => true], 'Paid.');
    }
}

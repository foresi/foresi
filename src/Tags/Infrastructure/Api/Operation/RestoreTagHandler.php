<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Tags\Application\Api\RestoreTagInput;
use Foresi\Tags\Application\TagWrites;

final readonly class RestoreTagHandler implements OperationHandler
{
    public function __construct(private TagWrites $writes, private TagAnswer $answer)
    {
    }

    public static function input(): string
    {
        return RestoreTagInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof RestoreTagInput);

        return $this->answer->of($this->writes->restore($input), 'Restored the tag %s on the records it was on.');
    }
}

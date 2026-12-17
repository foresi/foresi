<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagWrites;

final readonly class CreateTagHandler implements OperationHandler
{
    public function __construct(private TagWrites $writes, private TagAnswer $answer)
    {
    }

    public static function input(): string
    {
        return CreateTagInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof CreateTagInput);

        return $this->answer->of($this->writes->create($input), 'Created the tag %s.', true);
    }
}

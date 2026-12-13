<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\TagWrites;

final readonly class TrashTagHandler implements OperationHandler
{
    public function __construct(private TagWrites $writes, private TagAnswer $answer)
    {
    }

    public static function input(): string
    {
        return TrashTagInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof TrashTagInput);

        return $this->answer->of($this->writes->trash($input), 'Put the tag %s in the trash; it is removed for good after 30 days unless restored.');
    }
}

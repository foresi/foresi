<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Api\Operation;

use Foresi\Privacy\Application\Api\CloseRequestInput;
use Foresi\Privacy\Application\RequestWrites;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class CloseRequestHandler implements OperationHandler
{
    public function __construct(private RequestWrites $writes, private RequestAnswer $answer)
    {
    }

    public static function input(): string
    {
        return CloseRequestInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof CloseRequestInput);

        return $this->answer->of($this->writes->close($input), 'Closed the privacy request.');
    }
}

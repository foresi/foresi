<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Api\Operation;

use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\RequestWrites;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class StartExportHandler implements OperationHandler
{
    public function __construct(private RequestWrites $writes, private RequestAnswer $answer)
    {
    }

    public static function input(): string
    {
        return StartExportInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof StartExportInput);

        return $this->answer->of($this->writes->startExport($input), 'Started the export; get the request until export.state is ready.');
    }
}

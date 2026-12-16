<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Api\Operation;

use Foresi\Privacy\Application\Api\EraseRequestInput;
use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Infrastructure\Api\PrivacyJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class EraseRequestHandler implements OperationHandler
{
    public function __construct(private Erasures $erasures)
    {
    }

    public static function input(): string
    {
        return EraseRequestInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof EraseRequestInput);

        return new OperationOutput(PrivacyJson::erasure($this->erasures->erase($input->requestId, $input->delete)), 'Erased the person\'s data; answer the person and close the request.');
    }
}

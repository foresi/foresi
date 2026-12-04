<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Api\Operation;

use Foresi\Party\Application\CreateFirmInput;
use Foresi\Party\Application\FirmWrites;
use Foresi\Party\Application\Query\FirmDetails;
use Foresi\Party\Infrastructure\Api\FirmJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class CreateFirmHandler implements OperationHandler
{
    public function __construct(private FirmWrites $writes, private FirmDetails $details)
    {
    }

    public static function input(): string
    {
        return CreateFirmInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof CreateFirmInput);
        $firm = $this->writes->create($input);

        return new OperationOutput(FirmJson::detail($firm, $this->details->vatStatuses()), \sprintf('The firm "%s" is set up.', $firm->name()), '/api/v1/firm');
    }
}

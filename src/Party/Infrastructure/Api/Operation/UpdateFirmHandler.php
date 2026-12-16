<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Api\Operation;

use Foresi\Party\Application\FirmWrites;
use Foresi\Party\Application\Query\FirmDetails;
use Foresi\Party\Application\UpdateFirmInput;
use Foresi\Party\Infrastructure\Api\FirmJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class UpdateFirmHandler implements OperationHandler
{
    public function __construct(private FirmWrites $writes, private FirmDetails $details)
    {
    }

    public static function input(): string
    {
        return UpdateFirmInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof UpdateFirmInput);
        $firm = $this->writes->update($input);

        return new OperationOutput(FirmJson::detail($firm, $this->details->vatStatuses()), \sprintf('The firm "%s" is changed.', $firm->name()));
    }
}

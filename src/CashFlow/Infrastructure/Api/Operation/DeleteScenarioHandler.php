<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Api\Operation;

use Foresi\CashFlow\Application\DeleteScenarioInput;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class DeleteScenarioHandler implements OperationHandler
{
    public function __construct(private Scenarios $scenarios)
    {
    }

    public static function input(): string
    {
        return DeleteScenarioInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof DeleteScenarioInput);

        return new OperationOutput(['id' => $this->scenarios->delete($input), 'deleted' => true], 'Deleted the scenario.');
    }
}

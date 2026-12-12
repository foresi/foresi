<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Api\Operation;

use Foresi\CashFlow\Application\CreateScenarioInput;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class CreateScenarioHandler implements OperationHandler
{
    public function __construct(private Scenarios $scenarios, private ScenarioAnswer $answer)
    {
    }

    public static function input(): string
    {
        return CreateScenarioInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof CreateScenarioInput);

        return $this->answer->of($this->scenarios->create($input), 'Created the scenario %s.', created: true);
    }
}

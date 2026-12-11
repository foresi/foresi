<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Timesheet\Application\Api\RateWrites;
use Foresi\Timesheet\Application\Api\SetProjectHourlyRateInput;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Infrastructure\Api\TimesheetJson;

/**
 * time_entries.project_hourly_rate.set: the project's own rate as it now is.
 */
final readonly class SetProjectHourlyRateHandler implements OperationHandler
{
    public function __construct(private RateWrites $writes, private ProjectTimeSettings $settings)
    {
    }

    public static function input(): string
    {
        return SetProjectHourlyRateInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof SetProjectHourlyRateInput);
        $this->writes->set($input);
        $rate = $this->settings->ownHourlyRate($input->projectId);

        return new OperationOutput(
            TimesheetJson::hourlyRate($input->projectId, $rate),
            $rate instanceof \Foresi\Shared\Domain\Money ? 'Set the hourly rate of the project.' : 'The project has no hourly rate of its own now; the client\'s or the person\'s applies.',
        );
    }
}

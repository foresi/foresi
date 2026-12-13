<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Timesheet\Application\Api\TimeWrites;
use Foresi\Timesheet\Application\Api\UpdateTimeEntryInput;

/**
 * time_entries.update: the entry as it is now.
 */
final readonly class UpdateTimeEntryHandler implements OperationHandler
{
    public function __construct(private TimeWrites $writes, private TimesheetAnswers $answer)
    {
    }

    public static function input(): string
    {
        return UpdateTimeEntryInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof UpdateTimeEntryInput);

        return $this->answer->timeEntry($this->writes->updateEntry($input), 'Changed the time entry.');
    }
}

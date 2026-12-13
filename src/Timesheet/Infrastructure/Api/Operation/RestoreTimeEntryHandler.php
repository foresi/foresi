<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Timesheet\Application\Api\RestoreTimeEntryInput;
use Foresi\Timesheet\Application\Api\TimeWrites;

/**
 * time_entries.restore: the entry as it is now.
 */
final readonly class RestoreTimeEntryHandler implements OperationHandler
{
    public function __construct(private TimeWrites $writes, private TimesheetAnswers $answer)
    {
    }

    public static function input(): string
    {
        return RestoreTimeEntryInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof RestoreTimeEntryInput);

        return $this->answer->timeEntry($this->writes->restoreEntry($input), 'Restored the time entry.');
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Timesheet\Application\Api\TimeWrites;
use Foresi\Timesheet\Application\Api\TrashTimeEntryInput;

/**
 * time_entries.trash: the id of the entry in the trash.
 */
final readonly class TrashTimeEntryHandler implements OperationHandler
{
    public function __construct(private TimeWrites $writes)
    {
    }

    public static function input(): string
    {
        return TrashTimeEntryInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof TrashTimeEntryInput);

        return new OperationOutput(['id' => $this->writes->trashEntry($input), 'trashed' => true], 'Moved the time entry to the trash.');
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Infrastructure\Column;

use Foresi\Meetings\Application\View\MeetingTrashLists;
use Foresi\Meetings\Domain\Meeting;

/**
 * A meeting in the trash as its row shows it: the meeting, when it is held and when it was
 * deleted, as the page words them.
 */
final readonly class TrashedMeetingRow
{
    public function __construct(
        public Meeting $meeting,
        public string $when,
        public string $deleted,
    ) {
    }

    /**
     * The value of a field of the list, as RowConditions compares it.
     */
    public function value(string $field): mixed
    {
        return match ($field) {
            MeetingTrashLists::TITLE => $this->meeting->title(),
            MeetingTrashLists::HELD_ON => $this->meeting->heldOn(),
            MeetingTrashLists::DELETED_AT => $this->meeting->deletedAt(),
            default => null,
        };
    }
}

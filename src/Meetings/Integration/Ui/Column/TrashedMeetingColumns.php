<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Integration\Ui\Column;

use Foresi\Meetings\Application\View\MeetingTrashLists;
use Foresi\Meetings\Infrastructure\Column\TrashedMeetingRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the meetings in the trash, those the page always showed: the title, when it is
 * held and when it was deleted. The title names the row.
 */
final readonly class TrashedMeetingColumns implements DataSource
{
    public const string LIST = MeetingTrashLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }

        return [
            new Attribute('title', 'meetings.meetings.column.title', AttributeType::Text, static fn (TrashedMeetingRow $row): string => $row->meeting->title(), defaultVisible: true, defaultPosition: 10, cell: static fn (TrashedMeetingRow $row): string => $row->meeting->title(), locked: true, truncate: true),
            new Attribute('held_on', 'meetings.meetings.column.held_on', AttributeType::Date, static fn (TrashedMeetingRow $row): \DateTimeImmutable => $row->meeting->heldOn(), defaultVisible: true, defaultPosition: 20, cell: static fn (TrashedMeetingRow $row): string => $row->when),
            new Attribute('deleted_at', 'meetings.trash.column.deleted_at', AttributeType::Date, static fn (TrashedMeetingRow $row): ?\DateTimeImmutable => $row->meeting->deletedAt(), defaultVisible: true, defaultPosition: 30, cell: static fn (TrashedMeetingRow $row): string => $row->deleted, phone: false),
        ];
    }
}

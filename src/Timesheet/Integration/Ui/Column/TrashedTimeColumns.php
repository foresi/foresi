<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Ui\Column;

use Foresi\Shared\Application\Format\DurationText;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Timesheet\Application\TrashedTime;
use Foresi\Timesheet\Application\View\TrashedTimeLists;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the time in the trash of a project, those it always showed: the day, whose time
 * it is, how long, on which task, who deleted it and when.
 */
final readonly class TrashedTimeColumns implements DataSource
{
    public const string LIST = TrashedTimeLists::KEY;

    public function __construct(private TranslatorInterface $translator, private DurationText $duration)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'timesheet.time.trash.column.'.$key;
        $day = fn (TrashedTime $time): string => $time->workedOn->format($this->translator->trans('format.date'));
        $person = static fn (TrashedTime $time): string => $time->personName;
        $task = static fn (TrashedTime $time): ?string => $time->taskTitle;
        $deletedBy = static fn (TrashedTime $time): ?string => $time->deletedByName;
        $deletedAt = fn (TrashedTime $time): string => $time->deletedAt->format($this->translator->trans('format.datetime'));

        return [
            new Attribute('worked_on', $label('worked_on'), AttributeType::Date, static fn (TrashedTime $time): \DateTimeImmutable => $time->workedOn, defaultVisible: true, defaultPosition: 10, cell: $day, locked: true),
            new Attribute('person', $label('person'), AttributeType::Text, $person, defaultVisible: true, defaultPosition: 20, cell: $person, phone: false, truncate: true),
            new Attribute('duration', $label('duration'), AttributeType::Number, static fn (TrashedTime $time): int => $time->minutes, defaultVisible: true, defaultPosition: 30, cell: fn (TrashedTime $time): string => $this->duration->shown($time->minutes)),
            new Attribute('task', $label('task'), AttributeType::Text, $task, defaultVisible: true, defaultPosition: 40, cell: $task, phone: false, truncate: true),
            new Attribute('deleted_by', 'work.trash.column.deleted_by', AttributeType::Text, $deletedBy, defaultVisible: true, defaultPosition: 50, cell: $deletedBy, phone: false, truncate: true),
            new Attribute('deleted_at', 'work.trash.column.deleted_at', AttributeType::Text, $deletedAt, defaultVisible: true, defaultPosition: 60, cell: $deletedAt),
        ];
    }
}

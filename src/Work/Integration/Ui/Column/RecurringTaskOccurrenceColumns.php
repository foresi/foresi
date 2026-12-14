<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Ui\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\View\RecurringTaskOccurrenceLists;
use Foresi\Work\Infrastructure\Column\RecurringTaskOccurrenceRow;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the next tasks of a recurring task, those its page always showed: the date,
 * the title the task will get, and the days it is created and due. The date names the row.
 */
final readonly class RecurringTaskOccurrenceColumns implements DataSource
{
    public const string LIST = RecurringTaskOccurrenceLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $date = fn (\DateTimeImmutable $day): string => $day->format($this->translator->trans('format.date'));

        return [
            new Attribute('on', 'work.recurring.column.on', AttributeType::Date, static fn (RecurringTaskOccurrenceRow $row): \DateTimeImmutable => $row->on, defaultVisible: true, defaultPosition: 10, cell: static fn (RecurringTaskOccurrenceRow $row): string => $date($row->on), locked: true),
            new Attribute('title', 'work.recurring.column.title', AttributeType::Text, static fn (RecurringTaskOccurrenceRow $row): string => $row->title, defaultVisible: true, defaultPosition: 20, truncate: true),
            new Attribute('created', 'work.recurring.column.created', AttributeType::Date, static fn (RecurringTaskOccurrenceRow $row): \DateTimeImmutable => $row->createOn, defaultVisible: true, defaultPosition: 30, cell: static fn (RecurringTaskOccurrenceRow $row): string => $date($row->createOn), phone: false),
            new Attribute('due', 'work.recurring.column.due', AttributeType::Date, static fn (RecurringTaskOccurrenceRow $row): \DateTimeImmutable => $row->dueOn, defaultVisible: true, defaultPosition: 40, cell: static fn (RecurringTaskOccurrenceRow $row): string => $date($row->dueOn), phone: false),
        ];
    }
}

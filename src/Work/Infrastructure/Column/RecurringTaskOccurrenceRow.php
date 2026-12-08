<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Column;

use Foresi\Work\Application\View\RecurringTaskOccurrenceLists;

/**
 * A next task of a recurring task as its table shows it: the date of the occurrence, the title
 * the task will get, and the days it is created and due.
 */
final readonly class RecurringTaskOccurrenceRow
{
    public function __construct(
        public \DateTimeImmutable $on,
        public string $title,
        public \DateTimeImmutable $createOn,
        public \DateTimeImmutable $dueOn,
    ) {
    }

    /**
     * The value of a field of the list, as RowConditions compares it.
     */
    public function value(string $field): mixed
    {
        return match ($field) {
            RecurringTaskOccurrenceLists::ON => $this->on,
            RecurringTaskOccurrenceLists::TITLE => $this->title,
            RecurringTaskOccurrenceLists::CREATED => $this->createOn,
            RecurringTaskOccurrenceLists::DUE => $this->dueOn,
            default => null,
        };
    }
}

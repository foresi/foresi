<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Ui\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\View\SharedTaskLists;
use Foresi\Work\Infrastructure\Column\SharedTaskRow;

/**
 * The columns of the tasks shared with a guest on their own, those their start page always showed:
 * the title, the status and the due date.
 */
final readonly class SharedTaskColumns implements DataSource
{
    public const string LIST = SharedTaskLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $title = static fn (SharedTaskRow $row): string => $row->task->title;

        return [
            new Attribute('title', 'work.task.field.title', AttributeType::Text, $title, defaultVisible: true, defaultPosition: 10, cell: $title, locked: true, truncate: true),
            new Attribute('status', 'work.task.field.status', AttributeType::Text, static fn (SharedTaskRow $row): string => $row->task->statusName, defaultVisible: true, defaultPosition: 20, cell: static fn (SharedTaskRow $row): array => ['text' => $row->task->statusName, 'tone' => $row->statusTone]),
            new Attribute('due', 'work.task.field.due_on', AttributeType::Date, static fn (SharedTaskRow $row): ?\DateTimeImmutable => $row->task->dueOn, defaultVisible: true, defaultPosition: 30, cell: static fn (SharedTaskRow $row): array|string|null => $row->due, phone: false),
        ];
    }
}

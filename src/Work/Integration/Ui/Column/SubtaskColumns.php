<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Ui\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\View\SubtaskLists;
use Foresi\Work\Infrastructure\Column\SubtaskRow;

/**
 * The columns of the subtasks of a task, those its page always showed: the title, the status,
 * the responsible person and the due date.
 */
final readonly class SubtaskColumns implements DataSource
{
    public const string LIST = SubtaskLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'work.task.field.'.$key;

        return [
            new Attribute('title', $label('title'), AttributeType::Text, static fn (SubtaskRow $row): string => $row->task->title, defaultVisible: true, defaultPosition: 10, cell: static fn (SubtaskRow $row): string => $row->task->title, locked: true, truncate: true),
            new Attribute('status', $label('status'), AttributeType::Text, static fn (SubtaskRow $row): string => $row->task->statusName, defaultVisible: true, defaultPosition: 20, cell: static fn (SubtaskRow $row): array => ['text' => $row->task->statusName, 'tone' => $row->statusTone]),
            new Attribute('responsible', $label('responsible'), AttributeType::Text, static fn (SubtaskRow $row): string => $row->task->responsibleName ?? '', defaultVisible: true, defaultPosition: 30, cell: static fn (SubtaskRow $row): ?array => null === $row->responsibleSeed || null === $row->task->responsibleName ? null : ['avatar' => $row->responsibleSeed, 'user' => $row->responsibleUser, 'text' => $row->task->responsibleName], phone: false, truncate: true),
            new Attribute('due', $label('due_on'), AttributeType::Date, static fn (SubtaskRow $row): ?\DateTimeImmutable => $row->task->dueOn, defaultVisible: true, defaultPosition: 40, cell: static fn (SubtaskRow $row): array|string => $row->due ?? '', phone: false),
        ];
    }
}

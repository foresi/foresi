<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\TrashedTask;
use Foresi\Work\Application\View\TrashedTaskLists;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the tasks in the trash of a project, those it always showed: the title, the task
 * a subtask is under, who deleted it and when.
 */
final readonly class TrashedTaskColumns implements DataSource
{
    public const string LIST = TrashedTaskLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $title = static fn (TrashedTask $task): string => $task->title;
        $parent = static fn (TrashedTask $task): ?string => $task->parentTitle;
        $deletedBy = static fn (TrashedTask $task): ?string => $task->deletedByName;
        $deletedAt = fn (TrashedTask $task): string => $task->deletedAt->format($this->translator->trans('format.datetime'));

        return [
            new Attribute('title', 'work.task.field.title', AttributeType::Text, $title, defaultVisible: true, defaultPosition: 10, cell: $title, locked: true, truncate: true),
            new Attribute('parent', 'work.trash.column.parent', AttributeType::Text, $parent, defaultVisible: true, defaultPosition: 20, cell: $parent, phone: false, truncate: true),
            new Attribute('deleted_by', 'work.trash.column.deleted_by', AttributeType::Text, $deletedBy, defaultVisible: true, defaultPosition: 30, cell: $deletedBy, phone: false, truncate: true),
            new Attribute('deleted_at', 'work.trash.column.deleted_at', AttributeType::Text, $deletedAt, defaultVisible: true, defaultPosition: 40, cell: $deletedAt),
        ];
    }
}

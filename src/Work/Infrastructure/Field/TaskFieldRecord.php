<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Field;

use Foresi\Shared\Application\Field\FieldRecord;
use Foresi\Work\Application\TaskRow;
use Foresi\Work\Application\View\MyTaskLists;
use Foresi\Work\Application\View\ProjectTaskLists;
use Foresi\Work\Contract\Field\TaskExtension;
use Foresi\Work\Domain\Task;
use Foresi\Work\Infrastructure\Column\MyTaskLine;

/**
 * Tasks take custom fields (ADR 0045) through TaskExtension, in the task list of a project
 * and in My tasks, whose rows are MyTaskLines.
 */
final readonly class TaskFieldRecord implements FieldRecord
{
    public function record(): string
    {
        return TaskExtension::RECORD;
    }

    public function scope(): string
    {
        return 'tasks:read';
    }

    public function entity(): string
    {
        return Task::class;
    }

    public function extension(): string
    {
        return TaskExtension::class;
    }

    public function lists(): array
    {
        return [ProjectTaskLists::KEY => 't', MyTaskLists::KEY => 't'];
    }

    public function sorted(): array
    {
        return [];
    }

    public function id(mixed $row): string
    {
        $task = $row instanceof MyTaskLine ? $row->task : $row;
        \assert($task instanceof TaskRow);

        return $task->id;
    }
}

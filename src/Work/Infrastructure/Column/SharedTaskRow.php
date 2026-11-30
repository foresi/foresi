<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Column;

use Foresi\Work\Application\TaskRow;

/**
 * A task shared with a guest on its own, as a row of their start page: the task, its place among
 * the projects, the tone of its status, and its due date as the page shows it, red when overdue.
 */
final readonly class SharedTaskRow
{
    /**
     * @param array{text: string, tone: string}|string|null $due
     */
    public function __construct(
        public TaskRow $task,
        public int $group,
        public string $project,
        public string $statusTone,
        public array|string|null $due,
    ) {
    }
}

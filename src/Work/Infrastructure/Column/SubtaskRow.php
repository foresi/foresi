<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Column;

use Foresi\Work\Application\TaskRow;

/**
 * A subtask as a row of its task's page: the subtask, the tone of its status, the seed of its
 * responsible person's avatar, and its due date as the page shows it, red when it is overdue.
 */
final readonly class SubtaskRow
{
    /**
     * @param array{text: string, tone: string}|string|null $due
     */
    public function __construct(
        public TaskRow $task,
        public string $statusTone,
        public ?string $responsibleSeed,
        public ?string $responsibleUser,
        public array|string|null $due,
    ) {
    }
}

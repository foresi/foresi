<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags;

use Foresi\Tags\Contract\Tags;
use Foresi\Work\Contract\TaskPurge;

/**
 * A task deleted for good lets go of its tags, those in the trash too.
 */
final readonly class TaskTagsPurge implements TaskPurge
{
    public function __construct(private Tags $tags)
    {
    }

    public function purge(array $taskIds): void
    {
        foreach ($taskIds as $taskId) {
            $this->tags->forget(TaskTagTarget::KIND, $taskId);
        }
    }
}

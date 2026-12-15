<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Tags;

use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Work\Domain\Task;
use Foresi\Work\Integration\Tags\TaskTagTarget;

/**
 * Tasks as records the Tags module tags (spec 36.18): which task a person may
 * tag, what a kind other than a task answers, and a change that touches its task.
 */
final class TaskTagTargetTest extends WorkTestCase
{
    public function testOnlyAPersonWhoSeesATaskTagsIt(): void
    {
        $task = $this->tasks->create($this->project()->id(), 'Write')->id();

        self::assertTrue($this->target()->canTag(TaskTagTarget::KIND, $task));
        $this->signIn($this->guest);
        self::assertFalse($this->target()->canTag(TaskTagTarget::KIND, $task), 'a guest the project is not shared with');
    }

    public function testAnotherKindIsNoTask(): void
    {
        $task = $this->tasks->create($this->project()->id(), 'Write')->id();

        self::assertSame('Write', $this->target()->label(TaskTagTarget::KIND, $task));
        self::assertNull($this->target()->label('contact', $task));
        self::assertNull($this->target()->url('contact', $task));
        $this->clock->modify('+1 hour');
        $this->target()->tagsChanged('contact', $task);
        self::assertEquals(new \DateTimeImmutable('2026-11-10 09:00:00'), $this->stored($task)->updatedAt());
    }

    public function testAChangeOfItsTagsTouchesTheTask(): void
    {
        $task = $this->tasks->create($this->project()->id(), 'Write')->id();
        $this->clock->modify('+1 hour');

        $this->tasks->changeTags($task, [$this->tag('Urgent')]);

        self::assertEquals(new \DateTimeImmutable('2026-11-10 10:00:00'), $this->stored($task)->updatedAt());
    }

    private function target(): TaskTagTarget
    {
        return self::getContainer()->get(TaskTagTarget::class);
    }

    private function stored(string $id): Task
    {
        $this->em->clear();
        $task = $this->em->find(Task::class, $id);
        self::assertInstanceOf(Task::class, $task);

        return $task;
    }
}

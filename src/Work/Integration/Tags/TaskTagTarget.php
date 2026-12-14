<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags;

use Foresi\Audit\Application\AuditActor;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;
use Foresi\Work\Application\Tasks;
use Foresi\Work\Application\VisibleWork;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Contract\Event\TaskUpdated;
use Foresi\Work\Domain\Task;
use Foresi\Work\Infrastructure\Controller\TaskController;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The tasks carry the firm's tags (spec 36.18): whoever sees a task sees its
 * tags and ticks them, a guest too on the work shared with them, as with the
 * labels before. A scheduled job, which no one runs, tags the tasks it creates,
 * such as a recurring task's new task. Each change is in the task's history,
 * marks the task changed and names the field "tags" in its "updated" event.
 */
final readonly class TaskTagTarget implements TagTarget
{
    public const string KIND = 'task';

    public function __construct(
        private VisibleWork $work,
        private Tasks $tasks,
        private EventRecorder $events,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urls,
        private AuditActor $actor,
    ) {
    }

    public function kinds(): array
    {
        return [self::KIND];
    }

    public function kindLabel(string $kind): string
    {
        return 'work.tasks.title';
    }

    public function canSee(string $kind, string $id): bool
    {
        return $this->task($kind, $id) instanceof Task;
    }

    public function canTag(string $kind, string $id): bool
    {
        if (ActorKind::System === $this->actor->kind()) {
            return self::KIND === $kind && Id::isValid($id) && $this->tasks->task($id) instanceof Task;
        }

        return $this->canSee($kind, $id);
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->task($kind, $id)?->title();
    }

    public function url(string $kind, string $id): ?string
    {
        return $this->task($kind, $id) instanceof Task ? $this->urls->generate(TaskController::ROUTE, ['id' => $id]) : null;
    }

    public function auditRoot(string $kind, string $id): ?TagAuditRoot
    {
        return self::KIND === $kind ? new TagAuditRoot(Task::class, $id) : null;
    }

    public function tagsChanged(string $kind, string $id): void
    {
        // A merge reaches the tasks in the trash too, which no one sees.
        $task = self::KIND === $kind && Id::isValid($id) ? ($this->tasks->task($id) ?? $this->tasks->trashed($id)) : null;
        if (!$task instanceof Task) {
            return;
        }
        $task->touch(\DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->events->record(new TaskUpdated($task->id(), $task->project()->id(), [TaskUpdated::TAGS]));
    }

    private function task(string $kind, string $id): ?Task
    {
        if (self::KIND !== $kind || !Id::isValid($id)) {
            return null;
        }
        try {
            return $this->work->task($id);
        } catch (WorkRefused) {
            return null;
        }
    }
}

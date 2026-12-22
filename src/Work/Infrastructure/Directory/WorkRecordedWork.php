<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Directory;

use Foresi\Work\Application\Projects;
use Foresi\Work\Application\VisibleWork;
use Foresi\Work\Application\WorkVisibility;
use Foresi\Work\Contract\ProjectRef;
use Foresi\Work\Contract\RecordedWork;
use Foresi\Work\Contract\SeenDql;
use Foresi\Work\Contract\TaskRef;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\Task;
use Foresi\Work\Infrastructure\Doctrine\ScopedDql;

/**
 * Work's rules for what other modules record on work. Doctrine resolves ProjectRef
 * and TaskRef to Project and Task (WorkBundle::resolvedEntities), so a ref another
 * module holds is the entity itself.
 */
final readonly class WorkRecordedWork implements RecordedWork
{
    public function __construct(private VisibleWork $work, private WorkVisibility $visibility, private Projects $projects)
    {
    }

    public function canManage(): bool
    {
        return $this->visibility->canManage();
    }

    public function canSeeInternal(): bool
    {
        return $this->visibility->canSeeInternal();
    }

    public function project(string $id): ProjectRef
    {
        return $this->work->project($id);
    }

    public function managedProject(string $id): ProjectRef
    {
        return $this->work->managedProject($id);
    }

    public function task(string $id): TaskRef
    {
        return $this->work->task($id);
    }

    public function find(string $projectId): ?ProjectRef
    {
        return $this->projects->project($projectId);
    }

    public function findMany(array $ids): array
    {
        return $this->projects->many($ids);
    }

    public function canSeeTask(TaskRef $task): bool
    {
        return $this->visibility->canSeeTask($this->taskOf($task));
    }

    public function canRecordWork(ProjectRef $project, ?TaskRef $task): bool
    {
        return $this->visibility->canRecordWork($this->projectOf($project), $task instanceof TaskRef ? $this->taskOf($task) : null);
    }

    public function seesWorkOn(ProjectRef $project, ?TaskRef $task): bool
    {
        return $this->visibility->scope()->seesWorkOn($project, $task);
    }

    public function seenRecorded(string $project, string $task): SeenDql
    {
        return $this->seen(ScopedDql::recorded($this->visibility->scope(), $project, $task));
    }

    public function seenTasks(string $task): SeenDql
    {
        return $this->seen(ScopedDql::tasks($this->visibility->scope(), $task));
    }

    public function seenProjects(string $project): SeenDql
    {
        return $this->seen(ScopedDql::projects($this->visibility->scope(), $project));
    }

    private function seen(ScopedDql $scoped): SeenDql
    {
        $parameters = [];
        foreach ($scoped->parameters() as $name => [$value]) {
            if (\is_array($value)) {
                $parameters[$name] = array_values(array_filter($value, \is_string(...)));
            } elseif (\is_bool($value) || \is_string($value)) {
                $parameters[$name] = $value;
            } else {
                throw new \LogicException(\sprintf('The parameter %s of what the person sees is no flag, text or list of ids.', $name));
            }
        }

        return new SeenDql($scoped->joins, $scoped->where, $parameters);
    }

    private function projectOf(ProjectRef $project): Project
    {
        return $project instanceof Project ? $project : throw new \LogicException(\sprintf('A project is a %s, not a %s.', Project::class, $project::class));
    }

    private function taskOf(TaskRef $task): Task
    {
        return $task instanceof Task ? $task : throw new \LogicException(\sprintf('A task is a %s, not a %s.', Task::class, $task::class));
    }
}

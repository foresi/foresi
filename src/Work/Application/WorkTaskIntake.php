<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application;

use Foresi\Work\Contract\TaskIntake;
use Foresi\Work\Contract\TaskProject;
use Foresi\Work\Domain\ProjectVisibility;

/**
 * The contract over Work's own use cases: ManageTasks makes the task and
 * ManageSharing makes it private, in one unit, so every check, the event and
 * the audit are theirs.
 */
final readonly class WorkTaskIntake implements TaskIntake
{
    public function __construct(
        private ManageTasks $tasks,
        private ManageSharing $sharing,
        private Projects $store,
        private WorkUnit $unit,
        private WorkQueries $queries,
    ) {
    }

    public function create(string $projectId, string $title, ?string $responsibleId = null, ?\DateTimeImmutable $dueOn = null, bool $private = false): string
    {
        return $this->unit->run(function () use ($projectId, $title, $responsibleId, $dueOn, $private): string {
            try {
                $task = $this->tasks->create($projectId, $title, responsibleId: $responsibleId, dueOn: $dueOn);
            } catch (WorkRefused $refused) {
                throw 'name' === $refused->reason ? $refused->about('title') : $refused;
            }
            if ($private) {
                // Saved, so making it private finds it as the task page does.
                $this->store->flush();
                $this->sharing->makeTaskPrivate($task->id(), true);
            }

            return $task->id();
        });
    }

    public function projects(int $limit = 20): array
    {
        return array_map(static fn (ProjectRow $row): TaskProject => new TaskProject($row->id, $row->name, ProjectVisibility::Organisation === $row->visibility), $this->queries->taskableProjects(limit: $limit));
    }

    public function people(string $projectId): ?array
    {
        $people = $this->queries->projectPeople($projectId);

        return null === $people ? null : array_column(array_map(static fn (Choice $choice): array => ['id' => $choice->id, 'name' => $choice->name], $people), 'name', 'id');
    }
}

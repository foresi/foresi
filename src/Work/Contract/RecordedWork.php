<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

use Foresi\Shared\Contract\Refused;

/**
 * What a module that records something on work, such as time, needs of Work: the
 * projects and tasks the person sees, what the person may do with them, and the DQL
 * that keeps a query to what the person sees (since module API 4.0). The rules are
 * Work's own: a guest sees only what is shared with them, and only the owners and
 * team members manage work.
 */
interface RecordedWork
{
    /** Whether the person is an owner or a team member of the organisation, who manages work. */
    public function canManage(): bool;

    /** Whether the person sees what is internal to the organisation, such as its budgets and rates. */
    public function canSeeInternal(): bool;

    /**
     * A project the person sees, the archived ones too.
     *
     * @throws Refused unknown for no such project or one the person does not see
     */
    public function project(string $id): ProjectRef;

    /**
     * A project the person sees and manages.
     *
     * @throws Refused unknown for no such project or one the person does not see; not_allowed for one they do not manage
     */
    public function managedProject(string $id): ProjectRef;

    /**
     * A task out of the trash that the person sees.
     *
     * @throws Refused unknown for no such task or one the person does not see
     */
    public function task(string $id): TaskRef;

    /** A project whoever the person, for work that runs for the organisation, such as invoicing; null for no such project. */
    public function find(string $projectId): ?ProjectRef;

    /**
     * Projects whoever the person, as find() does, with one read.
     *
     * @param list<string> $ids
     *
     * @return array<string, ProjectRef> by id; an unknown id is missing
     */
    public function findMany(array $ids): array;

    public function canSeeTask(TaskRef $task): bool;

    /** Whether the person may record work on the project, on the task or on the project without one. */
    public function canRecordWork(ProjectRef $project, ?TaskRef $task): bool;

    /** Whether the person sees what is recorded on the task, or on the project without a task where the whole project is open to them. */
    public function seesWorkOn(ProjectRef $project, ?TaskRef $task): bool;

    /**
     * What is recorded on work and seen, such as time, on the aliases of the project
     * of the record and of its task, the task joined with LEFT JOIN. Whether the task
     * is in the trash is the query's to say.
     */
    public function seenRecorded(string $project, string $task): SeenDql;

    /** The tasks seen, on the alias of the task in the query. */
    public function seenTasks(string $task): SeenDql;

    /** The projects seen, the archived ones too, on the alias of the project in the query (since module API 4.8). */
    public function seenProjects(string $project): SeenDql;
}

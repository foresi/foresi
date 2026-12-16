<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

use Foresi\Shared\Contract\Refused;

/**
 * Tasks made by another module, such as an action item of a meeting's
 * minutes: the same task the task screen makes, under the person signed in,
 * with Work's own checks, its work.task.created event and its audit.
 */
interface TaskIntake
{
    /**
     * Joins the caller's transaction when one is open, so the task and what the
     * caller records with it are saved together or not at all.
     *
     * @param string|null             $responsibleId the membership of an active person of the organisation who sees the task, or null for nobody
     * @param \DateTimeImmutable|null $dueOn         the day it is due, or null for none
     * @param bool                    $private       seen only by the people it is shared with, its creator kept on it
     *
     * @return string the id of the task
     *
     * @throws Refused with Work's reasons, such as "unknown" for a project the person does not see, "archived", "name" or "responsible"
     */
    public function create(string $projectId, string $title, ?string $responsibleId = null, ?\DateTimeImmutable $dueOn = null, bool $private = false): string;

    /**
     * The active projects a new task of the person can go in, those they last added a
     * task to first, then by name (since module API 4.0).
     *
     * @return list<TaskProject>
     */
    public function projects(int $limit = 20): array;

    /**
     * Who may be responsible for a new task of the project: the active people who see all
     * of it that is not private (since module API 4.0).
     *
     * @return array<string, string>|null names by membership id, by name; null when the person does not see the project
     */
    public function people(string $projectId): ?array;
}
